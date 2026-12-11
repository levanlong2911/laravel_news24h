<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Services\Video\DesignDna\DesignDnaInputBuilder;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\Inspiration\InspirationService;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The controlled DNA restart of a moto project (video:moto-release --restart-dna): the project moves from the release it
 * pinned to the one release MotoPipelineRelease::RESTART_DNA allows, which changes only the pinned revisions of Phase 2 and
 * Phase 3, and lets go of the Phase 2 contract it pinned so its next DNA run is prepared under the new release.
 *
 * preview() reads the sources and the conditions and gives the plan with its hash; it writes nothing. apply() locks the
 * project, builds the plan again, compares its hash with the previewed one and, in one transaction, keeps the whole old
 * Phase 2 contract in the history of releases, pins the new release and removes the active contract. No model is called,
 * no run, DNA, design or approval is created, changed or deleted. Every other move keeps the policy of moveProblems().
 */
final class MotoReleaseTransitionService
{
    public const ACTOR = 'video:moto-release --restart-dna';

    public const UNDO_ACTOR = 'video:moto-release --restart-dna --undo';

    /** @var string the key of a history entry that undid a restart: the plan it was applied with and the restart it undid */
    public const UNDO_KEY = 'undo_restart_dna';

    /** @var array<string, PlanningStageName> for each phase a restart may change, the step whose runs pin a revision of it in input_json.phase_id */
    private const RESTARTED_RUNS = [
        'phase-2' => PlanningStageName::DESIGN_DNA,
        'phase-3' => PlanningStageName::YACHT_DESIGN,
    ];

    /** @var string the plan can be applied */
    public const READY = 'ready';

    /** @var string a condition keeps the project from moving; nothing is written */
    public const BLOCKED = 'blocked';

    /** @var string the project already moved; nothing is written again */
    public const ALREADY = 'already';

    /** @var string the project holds the target release with a Phase 2 contract of another revision: reported, never fixed silently */
    public const INCONSISTENT = 'inconsistent';

    /** @var list<string> the project metadata keys of the selections approved in the steps after the design, which a new design source would break */
    private const DOWNSTREAM_SELECTIONS = [
        'script_selection',
        'backgrounds_selection',
        'scenes_selection',
        'shots_selection',
        MotoCharacterReferenceService::SELECTION,
        'moto_reference_selection',
        MotoFilmApprovalService::SELECTION_KEY,
    ];

    /** @var list<PlanningStageName> the steps whose newest passed run is a source the plan reads */
    private const SOURCE_STAGES = [
        PlanningStageName::INSPIRATION,
        PlanningStageName::DESIGN_DNA,
        PlanningStageName::YACHT_DESIGN,
        PlanningStageName::MODEL_SHEET,
    ];

    public function __construct(
        private readonly PhaseResolver $resolver,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly DesignApprovalLock $approval,
        private readonly InspirationService $inspirations,
        private readonly DesignDnaService $dna,
    ) {}

    /**
     * @return array<string, mixed> the plan of the move: state, problems, the Phase 2 contract the project pins now, the revisions new Phase 2 and 3 runs will use, what is kept, what the user runs again and the plan hash. Reads only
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
                return ['state' => self::BLOCKED, 'problems' => ['Nguồn, hợp đồng hoặc trạng thái của dự án đã đổi so với bản xem trước (hash kế hoạch khác) — chạy xem trước lại rồi mới apply.']] + $plan + ['applied' => false, 'change' => null];
            }

            $metadata = (array) $project->metadata_json;
            $change = [
                'from' => $plan['from'],
                'to' => $to,
                'reason' => $reason,
                'actor' => $actor,
                'at' => now()->toIso8601String(),
                'selection_snapshot' => ['shots' => $metadata['shots_selection'] ?? null],
                'restart_dna' => [
                    'plan_hash' => $plan['plan_hash'],
                    'phases' => $plan['changed_phases'],
                    DesignDnaService::CONTRACT_KEY => $metadata[DesignDnaService::CONTRACT_KEY] ?? null,
                ],
            ];
            unset($metadata[DesignDnaService::CONTRACT_KEY]);
            $metadata[MotoPipelineRelease::KEY] = $to;
            $metadata[MotoPipelineRelease::HISTORY_KEY] = [...array_values((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? [])), $change];
            $this->projects->saveLockedMetadata($project, $metadata);

            return $plan + ['applied' => true, 'change' => $change];
        });
    }

    /**
     * @return array<string, mixed> the plan of undoing the restart the project is still under: back to the release it moved from,
     *                              with the Phase 2 contract kept in the restart's history entry pinned again once it is read back
     *                              from its DNA run and still replays. Reads only
     */
    public function previewUndo(string $projectId): array
    {
        return $this->undoPlan($this->projects->findProjectWithCategory($projectId), $projectId);
    }

    /**
     * Undoes the restart in one transaction of its own under the project lock: the plan is built again and must equal the
     * previewed one, then the release, the contract and a history entry are written together. Called inside a transaction of
     * the caller it runs as a savepoint of it and never commits it.
     *
     * @param  string  $expectedPlan  the plan hash previewUndo() gave
     * @return array<string, mixed> the plan built again under the lock, with applied and change (the history entry written, null when nothing was)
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
                return ['state' => self::BLOCKED, 'problems' => ['Nguồn, hợp đồng hoặc trạng thái của dự án đã đổi so với bản xem trước (hash kế hoạch khác) — chạy xem trước lại rồi mới apply.']] + $plan + ['applied' => false, 'change' => null];
            }

            $metadata = (array) $project->metadata_json;
            $history = array_values((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? []));
            $restart = $history[array_key_last($history)];
            $kept = $restart['restart_dna'][DesignDnaService::CONTRACT_KEY];
            $change = [
                'from' => $plan['from'],
                'to' => $plan['to'],
                'reason' => $reason,
                'actor' => $actor,
                'at' => now()->toIso8601String(),
                'selection_snapshot' => ['shots' => $metadata['shots_selection'] ?? null],
                self::UNDO_KEY => [
                    'plan_hash' => $plan['plan_hash'],
                    'restart_plan_hash' => $restart['restart_dna']['plan_hash'] ?? null,
                    'restart_at' => $restart['at'] ?? null,
                    'phases' => $restart['restart_dna']['phases'],
                ],
            ];

            if ($kept === null) {
                unset($metadata[DesignDnaService::CONTRACT_KEY]);
            } else {
                $metadata[DesignDnaService::CONTRACT_KEY] = $kept;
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
    private function undoPlan(?VideoProject $project, string $projectId): array
    {
        $plan = [
            'project_id' => $projectId,
            'from' => null,
            'to' => null,
            'state' => self::BLOCKED,
            'problems' => [],
            'dna_contract' => null,
            'changed_phases' => [],
            'next' => [],
            'sources' => [],
            'kept' => [
                'Mọi lượt đã chạy (Phase 1, DNA, thiết kế, model sheet) với raw response, snapshot, hash, chi phí và file của chúng.',
                'Lần restart và lần quay về đều ở lại trong lịch sử chuyển release (moto_pipeline_release_history).',
            ],
            'rerun' => [],
        ];

        if ($project === null) {
            return $this->hashed($plan, ['Không tìm thấy dự án.']);
        }

        $workflow = RetiredWorkflow::of($project);

        if (! MotoContract::is($workflow)) {
            return $this->hashed($plan, [RetiredWorkflow::message($workflow)]);
        }

        $metadata = (array) $project->metadata_json;
        $pinned = $metadata[MotoPipelineRelease::KEY] ?? null;
        $history = array_values(array_filter((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? []), 'is_array'));
        $last = $history === [] ? null : $history[array_key_last($history)];
        $plan['from'] = is_string($pinned) && $pinned !== '' ? $pinned : null;
        $facts = ['workflow' => $workflow, 'phase_2_contract' => $metadata[DesignDnaService::CONTRACT_KEY] ?? null, 'last_move' => $last];

        if (is_array($last[self::UNDO_KEY] ?? null) && ($last['to'] ?? null) === $plan['from']) {
            $plan['to'] = $plan['from'];
            $plan['problems'] = [];
            $plan['state'] = self::ALREADY;
            $plan['plan_hash'] = CanonicalJson::hash(['plan' => $plan, 'facts' => $facts]);
            $plan['message'] = "Dự án đã quay về {$plan['from']} — không ghi gì thêm.";

            return $plan;
        }

        $restart = MotoPipelineRelease::activeRestart($metadata);

        if ($restart === null) {
            return $this->hashed($plan, ['Dự án không ở trong lần restart DNA nào còn hiệu lực (lần chuyển gần nhất không phải --restart-dna, hoặc release đã đổi sau đó) — không có gì để quay về.'], $facts);
        }

        if (! is_array($last['restart_dna'] ?? null)) {
            return $this->hashed($plan, [is_array($last[MotoPipelineRelease::RESTART_STORY_KEY] ?? null)
                ? 'Lần chuyển gần nhất của dự án là --restart-story — quay về bằng --restart-story --undo trước rồi mới quay về lần restart DNA.'
                : 'Lần chuyển gần nhất của dự án là một lần chuyển release sau lần restart DNA — --undo chỉ quay về khi lần restart DNA là lần chuyển gần nhất.'], $facts);
        }

        $back = is_string($last['from'] ?? null) ? $last['from'] : null;
        $plan['to'] = $back;
        $plan['changed_phases'] = $restart['phases'];

        if ($back === null || (MotoPipelineRelease::RESTART_DNA[$back]['to'] ?? null) !== $plan['from']) {
            return $this->hashed($plan, ['Lần restart gần nhất không thuộc cặp release mà --restart-dna cho phép — không quay về bằng --undo.'], $facts);
        }

        $problems = [];

        if (($metadata[DesignDnaService::CONTRACT_KEY] ?? null) !== null) {
            $problems[] = 'Dự án đã ghim hợp đồng Phase 2 mới sau lần restart (một lượt DNA mới đã mở thiết kế) — đã có nguồn mới, không quay về bằng --undo.';
        }

        $restartEntry = (array) $last['restart_dna'];

        if (! array_key_exists(DesignDnaService::CONTRACT_KEY, $restartEntry)) {
            $problems[] = 'Lịch sử restart không lưu hợp đồng Phase 2 cũ — không biết ghim lại hợp đồng nào.';
        } elseif ($restartEntry[DesignDnaService::CONTRACT_KEY] !== null) {
            $kept = $restartEntry[DesignDnaService::CONTRACT_KEY];

            if (! is_array($kept)) {
                $problems[] = 'Hợp đồng Phase 2 lưu trong lịch sử không phải một hợp đồng — không ghim lại.';
            } else {
                $plan['dna_contract'] = [
                    'phase_id' => $kept['manifest']['phase']['id'] ?? null,
                    'revision' => $kept['manifest']['phase']['revision'] ?? ($kept['phase_revision'] ?? null),
                    'bundle_hash' => $kept['bundle_hash'] ?? null,
                    'dna_stage_id' => $kept['dna_stage_id'] ?? null,
                    'pinned_at' => $kept['pinned_at'] ?? null,
                    'sha256' => CanonicalJson::hash($kept),
                ];

                foreach ($this->contractProblems($projectId, $workflow, $back, $kept) as $why) {
                    $problems[] = "Hợp đồng Phase 2 lưu trong lịch sử không dùng được để ghim lại: {$why}.";
                }
            }
        }

        $newSources = [];

        foreach (self::RESTARTED_RUNS as $code => $stage) {
            if (! in_array($code, $restart['phases'], true)) {
                continue;
            }

            $ids = array_column((array) ($this->resolver->rule($workflow, $plan['from'], $code)['revisions'] ?? []), 'id');
            array_push($newSources, ...$this->stages->findSucceededStageIdsPinnedToPhases($projectId, $stage, $ids));
        }

        if ($newSources !== []) {
            $problems[] = 'Đã có '.count($newSources).' lượt chạy thành công theo release đích ('.implode(', ', $newSources).') — đã có nguồn mới, không quay về bằng --undo.';
        }

        [$guardProblems, $guardFacts] = $this->guards($projectId, $metadata);
        array_push($problems, ...$guardProblems);
        $plan['sources'] = $this->stages->findLatestSucceededStageIdsOfKinds($projectId, self::SOURCE_STAGES);
        $plan['source_fingerprints'] = $this->fingerprints($projectId, $plan['sources']);

        return $this->hashed($plan, $problems, $facts + ['sources' => $plan['sources'], 'new_sources' => $newSources] + $guardFacts);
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
            'dna_contract' => null,
            'changed_phases' => [],
            'next' => [],
            'sources' => [],
            'kept' => [
                'Mọi lượt đã chạy (Phase 1, DNA, thiết kế, model sheet) với raw response, snapshot, hash, chi phí và file của chúng.',
                'Hợp đồng Phase 2 đang ghim được lưu nguyên trong lịch sử chuyển release (moto_pipeline_release_history) trước khi bỏ ghim.',
                'Lượt Phase 1 đã đạt vẫn là nguồn của DNA mới: Phase 1 không đổi revision.',
                'Các phase khác giữ nguyên revision, schema, action và policy của release nguồn.',
            ],
            'rerun' => [
                'Phase 2 — tạo DNA mới theo prompt của release đích (gọi model, có thể tính phí).',
                'Phase 3 — mở thiết kế từ DNA mới; bước này ghim lại hợp đồng Phase 2 từ đúng lượt DNA mới.',
                'Model sheet của thiết kế mới.',
            ],
        ];

        if ($project === null) {
            return $this->hashed($plan, ['Không tìm thấy dự án.']);
        }

        $workflow = RetiredWorkflow::of($project);

        if (! MotoContract::is($workflow)) {
            return $this->hashed($plan, [RetiredWorkflow::message($workflow)]);
        }

        $metadata = (array) $project->metadata_json;
        $pinned = $metadata[MotoPipelineRelease::KEY] ?? null;
        $contract = is_array($metadata[DesignDnaService::CONTRACT_KEY] ?? null) ? $metadata[DesignDnaService::CONTRACT_KEY] : null;
        $plan['from'] = is_string($pinned) && $pinned !== '' ? $pinned : null;
        $plan['dna_contract'] = $contract === null ? null : [
            'phase_id' => $contract['manifest']['phase']['id'] ?? null,
            'revision' => $contract['manifest']['phase']['revision'] ?? ($contract['phase_revision'] ?? null),
            'bundle_hash' => $contract['bundle_hash'] ?? null,
            'dna_stage_id' => $contract['dna_stage_id'] ?? null,
            'pinned_at' => $contract['pinned_at'] ?? null,
            'sha256' => CanonicalJson::hash($contract),
        ];
        $facts = ['workflow' => $workflow, 'phase_2_contract' => $contract];

        if ($plan['from'] === null) {
            return $this->hashed($plan, ['Dự án chưa ghim release nào — không chuyển bằng --restart-dna.'], $facts);
        }

        if ($plan['from'] === $to) {
            return $this->moved($plan, $workflow, $contract, $facts);
        }

        $allowed = MotoPipelineRelease::RESTART_DNA[$plan['from']] ?? null;

        if ($allowed === null || $allowed['to'] !== $to) {
            return $this->hashed($plan, ['--restart-dna chỉ cho phép chuyển '.implode(', ', array_map(static fn (string $from, array $move): string => "{$from} → {$move['to']}", array_keys(MotoPipelineRelease::RESTART_DNA), MotoPipelineRelease::RESTART_DNA))." trong workflow ".MotoContract::WORKFLOW."; dự án đang ghim {$plan['from']}, đích {$to}. Các trường hợp khác dùng chính sách chuyển hiện tại (bỏ --restart-dna)."], $facts);
        }

        $problems = [];
        [$changed, $releaseProblems] = $this->compareReleases($workflow, $plan['from'], $to, $allowed['phases']);
        $plan['changed_phases'] = $changed;
        array_push($problems, ...$releaseProblems);
        [$plan['next'], $targetProblems] = $this->targets($project, $workflow, $to, $changed);
        array_push($problems, ...$targetProblems);

        $phaseOne = $this->inspirations->panel($projectId, DesignDnaInputBuilder::under($project, $to));
        $phaseOneStage = ($phaseOne['source_passed'] ?? false) && is_string($phaseOne['stage_id'] ?? null) ? $phaseOne['stage_id'] : null;

        if ($phaseOneStage === null) {
            $problems[] = 'Nguồn Phase 1 không còn đọc được theo cơ chế hiện hành (chưa đạt đánh giá nguồn hoặc lượt đã ghim không còn khớp) — DNA mới không có nguồn.';
        }

        [$guardProblems, $guardFacts] = $this->guards($projectId, $metadata);
        array_push($problems, ...$guardProblems);
        $plan['sources'] = ['phase_1_stage_id' => $phaseOneStage] + $this->stages->findLatestSucceededStageIdsOfKinds($projectId, self::SOURCE_STAGES);
        $plan['source_fingerprints'] = $this->fingerprints($projectId, $plan['sources']);

        return $this->hashed($plan, $problems, $facts + ['sources' => $plan['sources']] + $guardFacts);
    }

    /**
     * The conditions a restart and its undo both check, read as the rows are now: no design approved with its model sheet,
     * no selection of a later step, no run waiting or running, no render not ended, no design image in flight.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{0: list<string>, 1: array<string, mixed>} why the project cannot move now, and what was read (for the plan hash)
     */
    private function guards(string $projectId, array $metadata): array
    {
        $problems = [];
        $locked = $this->approval->holds($projectId);

        if ($locked) {
            $problems[] = 'Thiết kế đã khóa cùng model sheet (đã duyệt) — các bước sau dựng trên nó, không chuyển.';
        }

        $selections = [];

        foreach (self::DOWNSTREAM_SELECTIONS as $key) {
            if (($metadata[$key] ?? null) !== null) {
                $selections[$key] = CanonicalJson::hash($metadata[$key]);
                $problems[] = "Dự án có lựa chọn đã duyệt ở bước sau thiết kế ({$key}) — thay nguồn thiết kế sẽ phá vỡ nó, không chuyển.";
            }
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
            $problems[] = 'Đang có '.count($inFlightImages).' ảnh thiết kế đang xếp hàng hoặc đang render — đợi xong rồi xem trước lại.';
        }

        return [$problems, [
            'design_locked' => $locked,
            'selections' => $selections,
            'active' => ['stages' => $activeStages, 'renders' => $activeRenders, 'images' => $inFlightImages],
        ]];
    }

    /**
     * The project already holds the target release: nothing is written again. A contract is a valid new pin, and stays, only
     * when its phase is the target Phase 2 revision and it is exactly the contract DesignDnaService::contractFrom() reads from
     * the DNA run it names now: that run exists, belongs to the project, succeeded and passed its check, its manifest is the
     * pinned one and still replays to the pinned bundle hash. Any other contract is an inconsistent state, reported with every
     * reason and never fixed or unpinned here.
     *
     * @param  array<string, mixed>  $plan
     * @param  ?array<string, mixed>  $contract
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function moved(array $plan, string $workflow, ?array $contract, array $facts): array
    {
        $problems = $contract === null ? [] : $this->contractProblems($plan['project_id'], $workflow, $plan['to'], $contract);

        if ($problems === []) {
            $plan['problems'] = [];
            $plan['state'] = self::ALREADY;
            $plan['plan_hash'] = CanonicalJson::hash(['plan' => array_diff_key($plan, ['plan_hash' => true]), 'facts' => $facts]);
            $plan['message'] = $contract === null
                ? "Dự án đã ở {$plan['to']} và chưa ghim hợp đồng Phase 2 — không ghi gì thêm; lượt DNA mới dùng Phase 2 của release này."
                : "Dự án đã ở {$plan['to']} và đã ghim hợp đồng Phase 2 mới hợp lệ — giữ nguyên, không ghi gì thêm.";

            return $plan;
        }

        $plan['state'] = self::INCONSISTENT;
        $plan['problems'] = array_map(static fn (string $why): string => "Dự án đã ghim {$plan['to']} nhưng hợp đồng Phase 2 đang ghim không hợp lệ: {$why} — trạng thái không nhất quán, không báo thành công, không tự sửa hay bỏ ghim.", $problems);
        $plan['plan_hash'] = CanonicalJson::hash(['plan' => array_diff_key($plan, ['plan_hash' => true]), 'facts' => $facts]);

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $contract  the Phase 2 contract the project pins
     * @return list<string> why it is not a valid contract of the target release: empty when it is
     */
    private function contractProblems(string $projectId, string $workflow, string $to, array $contract): array
    {
        $target = array_column((array) ($this->resolver->rule($workflow, $to, 'phase-2')['revisions'] ?? []), 'id');
        $pinnedPhase = $contract['manifest']['phase']['id'] ?? null;

        if (! in_array($pinnedPhase, $target, true)) {
            return ['hợp đồng thuộc revision khác của Phase 2 (phase '.json_encode($pinnedPhase).')'];
        }

        $dnaStage = $contract['dna_stage_id'] ?? null;

        if (! is_string($dnaStage) || $dnaStage === '') {
            return ['hợp đồng không ghi lượt DNA nguồn'];
        }

        [$read, $why] = $this->dna->contractFrom($projectId, $dnaStage);

        if ($read === null) {
            return [(string) $why];
        }

        $problems = [];

        if (CanonicalJson::hash((array) ($contract['manifest'] ?? null)) !== CanonicalJson::hash($read['manifest'])) {
            $problems[] = 'manifest đang ghim khác manifest của lượt DNA nguồn';
        }

        if (! hash_equals($read['bundle_hash'], (string) ($contract['bundle_hash'] ?? ''))) {
            $problems[] = 'bundle hash đang ghim khác bundle dựng lại từ manifest ('.$read['bundle_hash'].')';
        }

        if ((int) ($contract['phase_revision'] ?? 0) !== $read['phase_revision']) {
            $problems[] = 'phase_revision đang ghim khác revision của manifest';
        }

        return $problems;
    }

    /**
     * @param  array<string, ?string>  $sources  the source runs the plan names, by role
     * @return array<string, ?array<string, mixed>> for each role, what its run is now: id, step, planning revision, status, input hash and the
     *                                              sha256 of the content read here (input, raw answer, output and the stored output hash); null when there is no run
     */
    public function fingerprints(string $projectId, array $sources): array
    {
        $rows = $this->stages->findStagesForFingerprint($projectId, array_values(array_filter($sources, 'is_string')));

        return array_map(static function (?string $id) use ($rows): ?array {
            $row = $id === null ? null : $rows->get($id);

            return $row === null ? ($id === null ? null : ['id' => $id, 'missing' => true]) : [
                'id' => (string) $row->id,
                'stage' => (string) $row->stage,
                'planning_revision' => (int) $row->planning_revision,
                'status' => (string) $row->status,
                'input_hash' => $row->input_hash,
                'content_sha256' => CanonicalJson::hash([
                    'input' => $row->input_json,
                    'raw_response' => $row->raw_response,
                    'output' => $row->output_json,
                    'output_hash' => $row->output_hash,
                ]),
            ];
        }, $sources);
    }

    /**
     * Every phase and action of both releases, as PhaseResolver resolves them (extends included), and the design format and
     * policy each release declares itself: only the allowed phases may differ.
     *
     * @param  list<string>  $allowed
     * @return array{0: list<string>, 1: list<string>} the phases whose pinned revision differs, and why the releases do not fit the restart
     */
    private function compareReleases(string $workflow, string $from, string $to, array $allowed): array
    {
        try {
            $now = $this->resolver->resolvedRelease($workflow, $from);
            $next = $this->resolver->resolvedRelease($workflow, $to);
        } catch (RuntimeException $e) {
            return [[], ['Release chưa khai đúng: '.$e->getMessage()]];
        }

        $declared = (array) config("video.superyacht.contracts.workflows.{$workflow}.releases");
        $problems = [];
        $codes = array_values(array_unique([...array_keys($now['phases']), ...array_keys($next['phases'])]));
        $changed = array_values(array_filter($codes, static fn (string $code): bool => ($now['phases'][$code] ?? null) != ($next['phases'][$code] ?? null)));
        $actions = array_values(array_unique([...array_keys($now['actions']), ...array_keys($next['actions'])]));

        if (($declared[$to]['extends'] ?? null) !== $from) {
            $problems[] = "{$to} không khai extends {$from}.";
        }

        if (array_diff($changed, $allowed) !== [] || array_diff($allowed, $changed) !== []) {
            $problems[] = 'Release đích phải đổi đúng pin của '.implode(', ', $allowed).'; so '.count($codes).' phase/action thấy đổi: '.(implode(', ', $changed) ?: 'không phase nào').'.';
        }

        foreach ($actions as $action) {
            if (($now['actions'][$action] ?? null) != ($next['actions'][$action] ?? null)) {
                $problems[] = "Action {$action} của release đích khác release nguồn.";
            }
        }

        foreach (['design_format', 'policy'] as $key) {
            if (($declared[$from][$key] ?? null) != ($declared[$to][$key] ?? null)) {
                $problems[] = "{$key} của release đích khác release nguồn.";
            }
        }

        return [$changed, $problems];
    }

    /**
     * @param  list<string>  $changed
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>} for each changed phase, the revision and bundle new runs will use under the target release, and why one is not published, its hash not the pinned one or a schema link missing
     */
    public function targets(VideoProject $project, string $workflow, string $to, array $changed): array
    {
        $categoryId = (string) $project->article?->category?->id;
        $release = $this->resolver->resolvedRelease($workflow, $to);
        $declared = $release['actions'] + (array) config("video.superyacht.contracts.workflows.{$workflow}.actions");
        $next = [];
        $problems = [];

        foreach ($changed as $code) {
            $action = array_key_first(array_filter($declared, static fn (array $definition): bool => ($definition['phase'] ?? null) === $code));

            if (! is_string($action)) {
                $problems[] = "Không có action nào đọc {$code} trong release đích.";

                continue;
            }

            try {
                $bundle = $this->resolver->forCategory($categoryId, $action, null, $to);
            } catch (RuntimeException $e) {
                $problems[] = "{$code} ({$action}) của release đích chưa phát hành đúng: ".$e->getMessage();

                continue;
            }

            $phase = $bundle->phase();
            $next[$code] = ['action' => $action, 'phase_id' => (string) $phase->id, 'revision' => (int) $phase->revision, 'sha256' => (string) $phase->content_sha256, 'bundle_hash' => $bundle->bundleHash()];

            if (! $bundle->ready() || $bundle->mismatches() !== []) {
                $problems[] = "{$code} ({$action}) của release đích chưa sẵn sàng: ".(implode('; ', $bundle->mismatches()) ?: 'thiếu schema hoặc liên kết schema').'.';
            }
        }

        return [$next, $problems];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<string>  $problems
     * @param  array<string, mixed>  $facts  what the plan read besides itself; no time of the preview
     * @return array<string, mixed>
     */
    private function hashed(array $plan, array $problems, array $facts = []): array
    {
        $plan['problems'] = $problems;
        $plan['state'] = $problems === [] ? self::READY : self::BLOCKED;
        $plan['plan_hash'] = CanonicalJson::hash(['plan' => $plan, 'facts' => $facts]);

        return $plan;
    }
}
