<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The controlled story restart of a moto project (video:moto-release --restart-story): the project moves from the release it
 * pinned to the one release MotoPipelineRelease::RESTART_STORY allows, which changes only the pinned revisions, the actions
 * and the policy of the ideas step, Phase 4 and Phase 5, and lets go of the script and background selections so the next
 * ideas, script and locations runs are prepared under the new release.
 *
 * preview() reads the sources and the conditions and gives the plan with its hash; it writes nothing. apply() locks the
 * project, builds the plan again, compares its hash with the previewed one and, in one transaction, keeps the release it
 * leaves and both selections in the history of releases, pins the new release and unsets the two selections. undo goes
 * back the same way, only while no ideas, script or locations run of the new release and no new selection exists. No
 * model is called; no run, DNA, design, model sheet, approval, image or file is created, changed or deleted.
 */
final class MotoStoryRestartService
{
    public const ACTOR = 'video:moto-release --restart-story';

    public const UNDO_ACTOR = 'video:moto-release --restart-story --undo';

    public const READY = MotoReleaseTransitionService::READY;

    public const BLOCKED = MotoReleaseTransitionService::BLOCKED;

    public const ALREADY = MotoReleaseTransitionService::ALREADY;

    /** @var array<string, PlanningStageName> for each phase the restart may change, the step whose runs pin a revision of it in input_json.phase_id */
    private const RESTARTED_RUNS = [
        'phase-4-ideas' => PlanningStageName::SCRIPT_IDEAS,
        'phase-4' => PlanningStageName::SCRIPT,
        'phase-5' => PlanningStageName::LOCATIONS,
    ];

    /** @var list<string> the selections the restart keeps in the history of releases and unsets: the script and the background set in use */
    private const SELECTIONS = [
        ScriptSourceService::SELECTION_KEY,
        LocationSourceService::SELECTION_KEY,
    ];

    /** @var list<string> the selections of Phase 6 and after: while one exists the story cannot restart */
    private const LATER_SELECTIONS = [
        'scenes_selection',
        'shots_selection',
        MotoCharacterReferenceService::SELECTION,
        'moto_reference_selection',
        MotoFilmApprovalService::SELECTION_KEY,
    ];

    /** @var list<PlanningStageName> the steps of Phase 6 and after: while the project has a run of one, whatever its status, the story cannot restart */
    private const LATER_STAGES = [
        PlanningStageName::SCENES,
        PlanningStageName::SHOTS,
        PlanningStageName::REFERENCE_REVIEW,
        PlanningStageName::CLIP_PLAN,
        PlanningStageName::FILM_PLAN,
        PlanningStageName::FILM_EDIT_PLAN,
        PlanningStageName::FILM_QC_REPORT,
        PlanningStageName::SOCIAL_PACKAGE,
        PlanningStageName::SOCIAL_REVIEW,
        PlanningStageName::KEYFRAME_PROMPT,
        PlanningStageName::CLIP_PROMPT,
    ];

    /** @var list<PlanningStageName> the steps whose newest passed run is a source the plan reads: the design chain, which stays, and the story steps, which restart */
    private const SOURCE_STAGES = [
        PlanningStageName::DESIGN_DNA,
        PlanningStageName::YACHT_DESIGN,
        PlanningStageName::MODEL_SHEET,
        PlanningStageName::SCRIPT_IDEAS,
        PlanningStageName::SCRIPT,
        PlanningStageName::LOCATIONS,
    ];

    public function __construct(
        private readonly PhaseResolver $resolver,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly MotoReleaseTransitionService $transitions,
    ) {}

    /**
     * @return array<string, mixed> the plan of the move: state, problems, the releases, the phases, actions and policy steps that change, the revisions new runs will use, the script and background selections now and those kept in the history, the sources, what is kept, what the user runs again and the plan hash. Reads only
     */
    public function preview(string $projectId, string $to): array
    {
        return $this->plan($this->projects->findProjectWithCategory($projectId), $projectId, $to);
    }

    /**
     * @param  string  $expectedPlan  the plan hash preview() gave
     * @return array<string, mixed> the plan built again under the project lock, with applied (whether the move was written) and change (the history entry written, null when nothing was)
     *
     * @throws InvalidArgumentException when no reason or no expected plan is given
     */
    public function apply(string $projectId, string $to, string $reason, string $expectedPlan, string $actor = self::ACTOR): array
    {
        if (trim($reason) === '' || trim($expectedPlan) === '') {
            throw new InvalidArgumentException('Cần lý do và hash kế hoạch của bản xem trước (--reason, --expected-plan).');
        }

        return DB::transaction(function () use ($projectId, $to, $reason, $expectedPlan, $actor): array {
            $project = $this->projects->lockProjectOrNull($projectId);
            $project?->loadMissing('article.category');
            $plan = $this->plan($project, $projectId, $to);

            if ($plan['state'] !== self::READY) {
                return $plan + ['applied' => false, 'change' => null];
            }

            if (! hash_equals($plan['plan_hash'], trim($expectedPlan))) {
                return ['state' => self::BLOCKED, 'problems' => ['Nguồn, lựa chọn hoặc trạng thái của dự án đã đổi so với bản xem trước (hash kế hoạch khác) — chạy xem trước lại rồi mới apply.']] + $plan + ['applied' => false, 'change' => null];
            }

            $metadata = (array) $project->metadata_json;
            $change = [
                'from' => $plan['from'],
                'to' => $to,
                'reason' => $reason,
                'actor' => $actor,
                'at' => now()->toIso8601String(),
                'selection_snapshot' => ['shots' => $metadata['shots_selection'] ?? null],
                MotoPipelineRelease::RESTART_STORY_KEY => [
                    'plan_hash' => $plan['plan_hash'],
                    'phases' => $plan['changed_phases'],
                    'actions' => $plan['changed_actions'],
                    'policy' => $plan['changed_policy'],
                    'release_snapshot' => $plan['release_snapshot'],
                    'selections' => array_combine(self::SELECTIONS, array_map(static fn (string $key): mixed => $metadata[$key] ?? null, self::SELECTIONS)),
                ],
            ];

            foreach (self::SELECTIONS as $key) {
                unset($metadata[$key]);
            }

            $metadata[MotoPipelineRelease::KEY] = $to;
            $metadata[MotoPipelineRelease::HISTORY_KEY] = [...array_values((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? [])), $change];
            $this->projects->saveLockedMetadata($project, $metadata);

            return $plan + ['applied' => true, 'change' => $change];
        });
    }

    /**
     * @return array<string, mixed> the plan of undoing the story restart the project is still under: back to the release it moved from, with the script and background selections kept in the restart's history entry set again. Reads only
     */
    public function previewUndo(string $projectId): array
    {
        return $this->undoPlan($this->projects->findProjectWithCategory($projectId), $projectId);
    }

    /**
     * @param  string  $expectedPlan  the plan hash previewUndo() gave
     * @return array<string, mixed> the plan built again under the project lock, with applied and change (the history entry written, null when nothing was)
     *
     * @throws InvalidArgumentException when no reason or no expected plan is given
     */
    public function applyUndo(string $projectId, string $reason, string $expectedPlan, string $actor = self::UNDO_ACTOR): array
    {
        if (trim($reason) === '' || trim($expectedPlan) === '') {
            throw new InvalidArgumentException('Cần lý do và hash kế hoạch của bản xem trước (--reason, --expected-plan).');
        }

        return DB::transaction(function () use ($projectId, $reason, $expectedPlan, $actor): array {
            $project = $this->projects->lockProjectOrNull($projectId);
            $project?->loadMissing('article.category');
            $plan = $this->undoPlan($project, $projectId);

            if ($plan['state'] !== self::READY) {
                return $plan + ['applied' => false, 'change' => null];
            }

            if (! hash_equals($plan['plan_hash'], trim($expectedPlan))) {
                return ['state' => self::BLOCKED, 'problems' => ['Nguồn, lựa chọn hoặc trạng thái của dự án đã đổi so với bản xem trước (hash kế hoạch khác) — chạy xem trước lại rồi mới apply.']] + $plan + ['applied' => false, 'change' => null];
            }

            $metadata = (array) $project->metadata_json;
            $history = array_values((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? []));
            $restart = $history[array_key_last($history)];
            $kept = (array) $restart[MotoPipelineRelease::RESTART_STORY_KEY]['selections'];
            $change = [
                'from' => $plan['from'],
                'to' => $plan['to'],
                'reason' => $reason,
                'actor' => $actor,
                'at' => now()->toIso8601String(),
                'selection_snapshot' => ['shots' => $metadata['shots_selection'] ?? null],
                MotoPipelineRelease::UNDO_RESTART_STORY_KEY => [
                    'plan_hash' => $plan['plan_hash'],
                    'restart_plan_hash' => $restart[MotoPipelineRelease::RESTART_STORY_KEY]['plan_hash'] ?? null,
                    'restart_at' => $restart['at'] ?? null,
                    'phases' => $restart[MotoPipelineRelease::RESTART_STORY_KEY]['phases'] ?? [],
                    'restored' => $plan['restored'],
                ],
            ];

            foreach (self::SELECTIONS as $key) {
                if (($kept[$key] ?? null) !== null) {
                    $metadata[$key] = $kept[$key];
                }
            }

            $metadata[MotoPipelineRelease::KEY] = $plan['to'];
            $metadata[MotoPipelineRelease::HISTORY_KEY] = [...$history, $change];
            $this->projects->saveLockedMetadata($project, $metadata);

            return $plan + ['applied' => true, 'change' => $change];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(?VideoProject $project, string $projectId, string $to): array
    {
        $plan = [
            'project_id' => $projectId,
            'from' => null,
            'to' => $to,
            'state' => self::BLOCKED,
            'problems' => [],
            'changed_phases' => [],
            'changed_actions' => [],
            'changed_policy' => [],
            'release_snapshot' => [],
            'next' => [],
            'selections' => [],
            'saved_selections' => [],
            'sources' => [],
            'kept' => [
                'DNA, thiết kế, model sheet cùng mọi lượt chạy (raw response, snapshot, hash, chi phí), mọi phê duyệt, ảnh và file của chúng.',
                'Mọi lượt ý tưởng, kịch bản, bối cảnh đã chạy và các phê duyệt của chúng: chỉ lựa chọn đang dùng được bỏ.',
                'Release đang ghim (pin các phase đổi) và hai lựa chọn script_selection, backgrounds_selection lưu nguyên trong lịch sử chuyển release (moto_pipeline_release_history) trước khi bỏ.',
                'Các phase khác giữ nguyên revision, schema, action và policy của release nguồn.',
            ],
            'rerun' => [
                'Phase 4 — đề xuất ý tưởng theo prompt của release đích (gọi model, có thể tính phí).',
                'Phase 4 — viết kịch bản từ ý tưởng được chọn, rồi duyệt kịch bản.',
                'Phase 5 — tạo địa điểm và bối cảnh từ kịch bản mới, duyệt bộ và render ảnh nền.',
            ],
        ];

        if ($project === null) {
            return self::hashed($plan, ['Không tìm thấy dự án.']);
        }

        $workflow = RetiredWorkflow::of($project);

        if (! MotoContract::is($workflow)) {
            return self::hashed($plan, [RetiredWorkflow::message($workflow)]);
        }

        $metadata = (array) $project->metadata_json;
        $pinned = $metadata[MotoPipelineRelease::KEY] ?? null;
        $plan['from'] = is_string($pinned) && $pinned !== '' ? $pinned : null;
        $plan['selections'] = self::selectionsOf($metadata);
        $facts = ['workflow' => $workflow, 'selections' => self::selectionHashes($metadata)];

        if ($plan['from'] === null) {
            return self::hashed($plan, ['Dự án chưa ghim release nào — không chuyển bằng --restart-story.'], $facts);
        }

        if ($plan['from'] === $to) {
            $plan['state'] = self::ALREADY;
            $plan['plan_hash'] = CanonicalJson::hash(['plan' => $plan, 'facts' => $facts]);
            $plan['message'] = "Dự án đã ở {$to} — không ghi gì thêm.";

            return $plan;
        }

        $allowed = MotoPipelineRelease::RESTART_STORY[$plan['from']] ?? null;

        if ($allowed === null || $allowed['to'] !== $to) {
            return self::hashed($plan, ['--restart-story chỉ cho phép chuyển '.implode(', ', array_map(static fn (string $from, array $move): string => "{$from} → {$move['to']}", array_keys(MotoPipelineRelease::RESTART_STORY), MotoPipelineRelease::RESTART_STORY))." trong workflow ".MotoContract::WORKFLOW."; dự án đang ghim {$plan['from']}, đích {$to}."], $facts);
        }

        $problems = [];
        [$changes, $releaseProblems] = $this->compareReleases($workflow, $plan['from'], $to, $allowed);
        $plan['changed_phases'] = $changes['phases'];
        $plan['changed_actions'] = $changes['actions'];
        $plan['changed_policy'] = $changes['policy'];
        $plan['release_snapshot'] = $changes['snapshot'];
        array_push($problems, ...$releaseProblems);

        if ($releaseProblems === []) {
            [$plan['next'], $targetProblems] = $this->transitions->targets($project, $workflow, $to, $changes['phases']);
            array_push($problems, ...$targetProblems);
        }

        $plan['saved_selections'] = array_values(array_filter(self::SELECTIONS, static fn (string $key): bool => ($metadata[$key] ?? null) !== null));
        [$guardProblems, $guardFacts] = $this->guards($projectId, $metadata);
        array_push($problems, ...$guardProblems);
        $plan['sources'] = $this->stages->findLatestSucceededStageIdsOfKinds($projectId, self::SOURCE_STAGES);
        $plan['source_fingerprints'] = $this->transitions->fingerprints($projectId, $plan['sources']);

        return self::hashed($plan, $problems, $facts + ['sources' => $plan['sources']] + $guardFacts);
    }

    /**
     * @return array<string, mixed>
     */
    private function undoPlan(?VideoProject $project, string $projectId): array
    {
        $plan = [
            'project_id' => $projectId,
            'from' => null,
            'to' => null,
            'state' => self::BLOCKED,
            'problems' => [],
            'changed_phases' => [],
            'selections' => [],
            'restored' => [],
            'sources' => [],
            'kept' => [
                'Mọi lượt đã chạy, phê duyệt, ảnh và file giữ nguyên.',
                'Lần restart và lần quay về đều ở lại trong lịch sử chuyển release (moto_pipeline_release_history).',
            ],
        ];

        if ($project === null) {
            return self::hashed($plan, ['Không tìm thấy dự án.']);
        }

        $workflow = RetiredWorkflow::of($project);

        if (! MotoContract::is($workflow)) {
            return self::hashed($plan, [RetiredWorkflow::message($workflow)]);
        }

        $metadata = (array) $project->metadata_json;
        $pinned = $metadata[MotoPipelineRelease::KEY] ?? null;
        $history = array_values(array_filter((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? []), 'is_array'));
        $last = $history === [] ? null : $history[array_key_last($history)];
        $plan['from'] = is_string($pinned) && $pinned !== '' ? $pinned : null;
        $plan['selections'] = self::selectionsOf($metadata);
        $facts = ['workflow' => $workflow, 'selections' => self::selectionHashes($metadata), 'last_move' => $last];

        if (is_array($last[MotoPipelineRelease::UNDO_RESTART_STORY_KEY] ?? null) && ($last['to'] ?? null) === $plan['from']) {
            $plan['to'] = $plan['from'];
            $plan['state'] = self::ALREADY;
            $plan['plan_hash'] = CanonicalJson::hash(['plan' => $plan, 'facts' => $facts]);
            $plan['message'] = "Dự án đã quay về {$plan['from']} — không ghi gì thêm.";

            return $plan;
        }

        $restart = $last[MotoPipelineRelease::RESTART_STORY_KEY] ?? null;

        if (! is_array($restart) || ($last['to'] ?? null) !== $plan['from']) {
            return self::hashed($plan, ['Lần chuyển gần nhất của dự án không phải --restart-story còn hiệu lực (hoặc release đã đổi sau đó) — không có gì để quay về.'], $facts);
        }

        $back = is_string($last['from'] ?? null) ? $last['from'] : null;
        $plan['to'] = $back;
        $plan['changed_phases'] = array_values(array_filter((array) ($restart['phases'] ?? []), 'is_string'));

        if ($back === null || (MotoPipelineRelease::RESTART_STORY[$back]['to'] ?? null) !== $plan['from']) {
            return self::hashed($plan, ['Lần restart gần nhất không thuộc cặp release mà --restart-story cho phép — không quay về bằng --undo.'], $facts);
        }

        $problems = [];
        $kept = $restart['selections'] ?? null;

        if (! is_array($kept) || array_diff(self::SELECTIONS, array_keys($kept)) !== []) {
            $problems[] = 'Lịch sử restart không lưu đủ hai lựa chọn script_selection và backgrounds_selection — không biết đặt lại lựa chọn nào.';
            $kept = [];
        }

        foreach (self::SELECTIONS as $key) {
            if (($metadata[$key] ?? null) !== null) {
                $problems[] = "Dự án đã có lựa chọn mới ({$key}) sau lần restart — đã có nhánh mới, không trộn hai nhánh, không quay về bằng --undo.";
            }
        }

        $newRuns = [];

        foreach (self::RESTARTED_RUNS as $code => $stage) {
            if (! in_array($code, $plan['changed_phases'], true)) {
                continue;
            }

            $ids = array_column((array) ($this->resolver->rule($workflow, $plan['from'], $code)['revisions'] ?? []), 'id');
            array_push($newRuns, ...$this->stages->findStageIdsPinnedToPhases($projectId, $stage, $ids));
        }

        if ($newRuns !== []) {
            $problems[] = 'Đã có '.count($newRuns).' lượt ý tưởng, kịch bản hoặc bối cảnh theo release đích ('.implode(', ', $newRuns).') — đã có nhánh mới, không quay về bằng --undo.';
        }

        $restored = [];

        foreach (self::SELECTIONS as $key) {
            if (($kept[$key] ?? null) !== null) {
                $restored[$key] = self::stageOfSelection($key, $kept[$key]);
            }
        }

        $plan['restored'] = array_map(static fn (?string $stageId): array => ['stage_id' => $stageId], $restored);
        $fingerprints = $this->transitions->fingerprints($projectId, $restored);

        foreach ($restored as $key => $stageId) {
            if ($stageId === null || ($fingerprints[$key]['missing'] ?? false)) {
                $problems[] = "Lựa chọn {$key} lưu trong lịch sử không còn trỏ tới lượt chạy của dự án — không đặt lại.";
            }
        }

        [$guardProblems, $guardFacts] = $this->guards($projectId, $metadata);
        array_push($problems, ...$guardProblems);
        $plan['sources'] = $this->stages->findLatestSucceededStageIdsOfKinds($projectId, self::SOURCE_STAGES);
        $plan['source_fingerprints'] = $this->transitions->fingerprints($projectId, $plan['sources']);

        return self::hashed($plan, $problems, $facts + ['sources' => $plan['sources'], 'new_runs' => $newRuns, 'kept' => CanonicalJson::hash($kept), 'restored' => $fingerprints] + $guardFacts);
    }

    /**
     * The conditions the restart and its undo both check, read as the rows are now: no selection and no run of Phase 6 or
     * later, no run waiting or running, no render not ended, no image in flight.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{0: list<string>, 1: array<string, mixed>} why the project cannot move now, and what was read (for the plan hash)
     */
    private function guards(string $projectId, array $metadata): array
    {
        $problems = [];
        $later = [];

        foreach (self::LATER_SELECTIONS as $key) {
            if (($metadata[$key] ?? null) !== null) {
                $later[$key] = CanonicalJson::hash($metadata[$key]);
                $problems[] = "Dự án đã có lựa chọn của Phase 6 trở đi ({$key}) — dựng trên kịch bản và bối cảnh hiện tại, không restart câu chuyện.";
            }
        }

        $laterRuns = array_values(array_map(static fn (PlanningStageName $stage): string => $stage->value, array_filter(self::LATER_STAGES, fn (PlanningStageName $stage): bool => $this->stages->existsStageOfKind($projectId, $stage))));

        if ($laterRuns !== []) {
            $problems[] = 'Dự án đã có lượt chạy của Phase 6 trở đi ('.implode(', ', $laterRuns).') — không restart câu chuyện.';
        }

        $activeStages = $this->stages->findActiveStagesOfProject($projectId)->map(static fn ($stage): string => $stage->stage.':'.$stage->id)->values()->all();
        $activeRenders = $this->renders->findActiveRenderIdsOfProject($projectId)->all();
        $inFlightImages = $this->images->findInFlightImageIdsOfProject($projectId)->all();

        if ($activeStages !== []) {
            $problems[] = 'Đang có lượt chờ hoặc chạy: '.implode(', ', $activeStages).' — đợi xong hoặc huỷ rồi xem trước lại.';
        }

        if ($activeRenders !== []) {
            $problems[] = 'Đang có '.count($activeRenders).' job render chưa kết thúc — đợi xong rồi xem trước lại.';
        }

        if ($inFlightImages !== []) {
            $problems[] = 'Đang có '.count($inFlightImages).' ảnh đang xếp hàng hoặc đang render — đợi xong rồi xem trước lại.';
        }

        return [$problems, [
            'later_selections' => $later,
            'later_runs' => $laterRuns,
            'active' => ['stages' => $activeStages, 'renders' => $activeRenders, 'images' => $inFlightImages],
        ]];
    }

    /**
     * Every phase and action of both releases, as PhaseResolver resolves them (extends included), and the design format and
     * policy each release declares itself: only the phases, actions and policy steps RESTART_STORY names may differ, and each
     * of them must.
     *
     * @param  array{to: string, phases: list<string>, actions: list<string>, policy: list<string>}  $allowed
     * @return array{0: array{phases: list<string>, actions: list<string>, policy: list<string>, snapshot: array<string, mixed>}, 1: list<string>} what differs, the rules the source release pins for the changed phases, and why the releases do not fit the restart
     */
    private function compareReleases(string $workflow, string $from, string $to, array $allowed): array
    {
        $changes = ['phases' => [], 'actions' => [], 'policy' => [], 'snapshot' => []];

        try {
            $now = $this->resolver->resolvedRelease($workflow, $from);
            $next = $this->resolver->resolvedRelease($workflow, $to);
        } catch (RuntimeException $e) {
            return [$changes, ['Release chưa khai đúng: '.$e->getMessage()]];
        }

        $declared = (array) config("video.superyacht.contracts.workflows.{$workflow}.releases");
        $problems = [];
        $codes = array_values(array_unique([...array_keys($now['phases']), ...array_keys($next['phases'])]));
        $actions = array_values(array_unique([...array_keys($now['actions']), ...array_keys($next['actions'])]));
        $policyFrom = (array) ($declared[$from]['policy'] ?? []);
        $policyTo = (array) ($declared[$to]['policy'] ?? []);
        $steps = array_values(array_unique([...array_keys($policyFrom), ...array_keys($policyTo)]));
        $changes['phases'] = array_values(array_filter($codes, static fn (string $code): bool => ($now['phases'][$code] ?? null) != ($next['phases'][$code] ?? null)));
        $changes['actions'] = array_values(array_filter($actions, static fn (string $action): bool => ($now['actions'][$action] ?? null) != ($next['actions'][$action] ?? null)));
        $changes['policy'] = array_values(array_filter($steps, static fn (string $step): bool => ($policyFrom[$step] ?? null) != ($policyTo[$step] ?? null)));
        $changes['snapshot'] = ['release' => $from, 'phases' => array_intersect_key($now['phases'], array_flip($changes['phases']))];

        if (($declared[$to]['extends'] ?? null) !== $from) {
            $problems[] = "{$to} không khai extends {$from}.";
        }

        foreach (['phases' => 'pin của phase', 'actions' => 'action', 'policy' => 'policy'] as $kind => $label) {
            if (array_diff($changes[$kind], $allowed[$kind]) !== [] || array_diff($allowed[$kind], $changes[$kind]) !== []) {
                $problems[] = "Release đích phải đổi đúng {$label} ".implode(', ', $allowed[$kind]).'; thấy đổi: '.(implode(', ', $changes[$kind]) ?: 'không mục nào').'.';
            }
        }

        if (($declared[$from]['design_format'] ?? null) != ($declared[$to]['design_format'] ?? null)) {
            $problems[] = 'design_format của release đích khác release nguồn.';
        }

        return [$changes, $problems];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, ?array<string, mixed>> for the script and background selections, what the preview shows: the run in use, its approval, its hashes and the sha256 of the whole selection; null when none is set
     */
    private static function selectionsOf(array $metadata): array
    {
        $shown = [];

        foreach (self::SELECTIONS as $key) {
            $selection = $metadata[$key] ?? null;
            $shown[$key] = ! is_array($selection) ? null : [
                'stage_id' => self::stageOfSelection($key, $selection),
                'approval_id' => $key === ScriptSourceService::SELECTION_KEY ? ($selection['approval_id'] ?? null) : ($selection['text']['approval_id'] ?? null),
                'content_hash' => $key === ScriptSourceService::SELECTION_KEY ? ($selection['content_hash'] ?? null) : ($selection['text']['content_hash'] ?? null),
                'version' => $selection['version'] ?? null,
                'sha256' => CanonicalJson::hash($selection),
            ];
        }

        return $shown;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, ?string> the sha256 of each selection the restart keeps and unsets, null when none is set
     */
    private static function selectionHashes(array $metadata): array
    {
        return array_combine(self::SELECTIONS, array_map(static fn (string $key): ?string => ($metadata[$key] ?? null) === null ? null : CanonicalJson::hash($metadata[$key]), self::SELECTIONS));
    }

    private static function stageOfSelection(string $key, mixed $selection): ?string
    {
        $id = $key === ScriptSourceService::SELECTION_KEY ? ($selection['stage_id'] ?? null) : ($selection['text']['stage_id'] ?? null);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<string>  $problems
     * @param  array<string, mixed>  $facts  what the plan read besides itself; no time of the preview
     * @return array<string, mixed>
     */
    private static function hashed(array $plan, array $problems, array $facts = []): array
    {
        $plan['problems'] = $problems;
        $plan['state'] = $problems === [] ? self::READY : self::BLOCKED;
        $plan['plan_hash'] = CanonicalJson::hash(['plan' => $plan, 'facts' => $facts]);

        return $plan;
    }
}
