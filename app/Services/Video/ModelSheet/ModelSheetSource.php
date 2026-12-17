<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Design\DesignService;
use App\Services\Video\DesignApprovalLock;
use App\Video\Llm\JsonAnswer;
use App\Video\ModelSheet\ModelSheetFacts;
use App\Video\ModelSheet\ModelSheetMaster;
use App\Video\ModelSheet\ModelSheetQaSchema;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDesign;
use App\Video\Moto\MotoSheetPrompt;
use App\Video\YachtDesign\DesignRunPolicy;
use RuntimeException;

/**
 * What a model-sheet set is opened from: the project's workflow, its current Phase 3 design that passed its check, the
 * raw design and its canonical hash, and the set input and snapshot composed from them — for a yacht the facts the QA
 * reads, for a moto the prompt written from the design. Reads only.
 */
final class ModelSheetSource
{
    /** @var array<string, array<string, mixed>> the design panel of each project, read once in a request */
    private array $designPanels = [];

    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly DesignService $design,
        private readonly DesignApprovalLock $approval,
    ) {}

    /** @param array<string, mixed> $panel the design panel a page already built, so it is not built again */
    public function keepDesignPanel(string $projectId, array $panel): void
    {
        $this->designPanels[$projectId] = $panel;
    }

    /**
     * Nguồn chung cho model sheet: project thuộc workflow của category yacht, bản thiết kế Phase 3 hiện hành đạt kiểm,
     * raw JSON và hash canonical. Không đổi trường riêng của một tàu.
     *
     * @return array{0: VideoPlanningStage, 1: array<string, mixed>, 2: string, 3: string, 4: string}
     */
    public function context(string $projectId, bool $fresh = false): array
    {
        $project = $this->projects->findProjectWithCategory($projectId) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $category = $project->article?->category ?? throw new RuntimeException('Dự án không gắn bài viết có chủ đề — model sheet không áp dụng.');
        $workflow = (string) (config('video.superyacht.contracts.categories')[$category->slug] ?? '');

        if (! self::sheetWorkflow($workflow)) {
            throw new RuntimeException('Model sheet chỉ áp dụng cho chủ đề ánh xạ tới workflow '.config('video.superyacht.workflow_code').' hoặc '.MotoContract::WORKFLOW."; chủ đề {$category->slug} không thuộc workflow này.");
        }

        $panel = $this->designPanel($projectId, $fresh);

        // Bản thiết kế đã chạy (theo prompt của chính nó) vẫn là nguồn khi prompt Phase 3 lên revision mới; chỉ DNA
        // nguồn đổi mới làm bản cũ hết hiệu lực.
        if ($panel['dna_stale'] || ! MotoCheckRules::usable((array) ($panel['check'] ?? [])) || ! is_string($panel['stage_id'])) {
            throw new RuntimeException('Chưa có bản thiết kế Phase 3 đạt kiểm tự động cho Design DNA hiện hành.');
        }

        $stage = $this->stages->findStageForProjectWithSnapshot($projectId, $panel['stage_id']);

        if ($stage === null || $stage->status !== VideoPlanningStageStatus::SUCCEEDED->value) {
            throw new RuntimeException('Bản thiết kế nguồn không thuộc dự án hoặc chưa chạy thành công.');
        }

        if (($problem = DesignRunPolicy::integrityProblem($stage, $workflow)) !== null) {
            throw new RuntimeException($problem);
        }

        if (($problem = $this->approval->restartProblem($projectId, $stage, $workflow)) !== null) {
            throw new RuntimeException($problem);
        }

        $raw = (string) $stage->raw_response;
        $design = MotoDesign::decodedRows($raw, is_array($stage->input_json) ? $stage->input_json : []) ?? JsonAnswer::object($raw);
        $canonicalHash = ModelSheetService::designHash($stage, $workflow);

        if ($design === null || ! is_string($canonicalHash) || $canonicalHash === '') {
            throw new RuntimeException('Bản thiết kế nguồn không đọc được JSON hoặc thiếu hash canonical.');
        }

        return [$stage, $design, $canonicalHash, (string) $category->id, $workflow];
    }

    public static function sheetWorkflow(string $workflow): bool
    {
        return $workflow !== '' && ($workflow === (string) config('video.superyacht.workflow_code') || MotoContract::is($workflow));
    }

    public function workflowOf(string $projectId): string
    {
        $slug = $this->projects->findProjectWithCategory($projectId)?->article?->category?->slug;

        return (string) (config('video.superyacht.contracts.categories')[$slug ?? ''] ?? '');
    }

    /** @return array{0: VideoPlanningStage, 1: string} */
    public function readApprovedSource(string $projectId): array
    {
        try {
            [$stage, , $canonicalHash] = $this->context($projectId);

            return [$stage, $canonicalHash];
        } catch (RuntimeException $current) {
            $project = $this->projects->findProjectWithCategory($projectId);
            $workflow = (string) (config('video.superyacht.contracts.categories')[$project?->article?->category?->slug ?? ''] ?? '');
            $stage = $this->stages->findLatestSucceededStageOfKindWithSnapshot($projectId, PlanningStageName::YACHT_DESIGN);
            $canonicalHash = $stage === null ? null : ModelSheetService::designHash($stage, $workflow);

            if (! self::sheetWorkflow($workflow) || $stage === null
                || ! MotoCheckRules::usable($this->approval->checkOf($stage)) || ! is_string($canonicalHash) || $canonicalHash === ''
                || DesignRunPolicy::integrityProblem($stage, $workflow) !== null) {
                throw $current;
            }

            return [$stage, $canonicalHash];
        }
    }

    /** @return array<string, mixed> the design panel of the project: once per chain of reads, otherwise once per instance */
    public function designPanel(string $projectId, bool $fresh = false): array
    {
        if ($fresh) {
            return $this->designPanels[$projectId] = $this->design->panel($projectId);
        }

        if (ModelSheetReads::running()) {
            return ModelSheetReads::remember('panel', $projectId, fn (): array => $this->design->panel($projectId));
        }

        return $this->designPanels[$projectId] ??= $this->design->panel($projectId);
    }

    /**
     * The identity (input and snapshot) of the set of the project's current design. It reads stored rows and calls no model;
     * opening the set is ModelSheetSets::activeSet(), which opens and sends sets for the moto workflow only.
     *
     * @return array{0: VideoPlanningStage, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    public function source(string $projectId, bool $fresh = false): array
    {
        [$stage, $design, $canonicalHash, $categoryId, $workflow] = $this->context($projectId, $fresh);
        $designPhase = $this->phases->findPhase($stage->input_json['phase_id'] ?? null) ?? throw new RuntimeException('Không tìm thấy prompt phase-3 mà bản thiết kế đã dùng.');

        if (MotoContract::is($workflow)) {
            return self::motoSource($stage, $design, $canonicalHash, $designPhase);
        }

        // Chỉ đọc lịch sử: the identity of a set of the retired yacht workflow, so ModelSheetSets finds the set it already
        // opened; that set is shown and never opened anew, rendered, checked or sent (ModelSheetSets::activeSet()).

        $config = (array) config('video.superyacht.model_sheet');
        $qaPhase = $this->phases->findCurrentRevisions($categoryId, $workflow, (string) $config['qa']['phase_code'])
            ->where('status', AiPhase::PUBLISHED)
            ->values();

        if ($qaPhase->count() !== 1 || ! hash_equals((string) $qaPhase->first()->content_sha256, hash('sha256', (string) $qaPhase->first()->prompt_content))) {
            throw new RuntimeException('Không có đúng một revision hiện hành hợp lệ của prompt QA '.$config['qa']['phase_code'].' cho chủ đề này.');
        }

        $qaPhase = $qaPhase->first();
        $master = ModelSheetMaster::fromConfig();
        $views = ModelSheetService::views($config, $master, $design);
        $facts = (new ModelSheetFacts($design, array_map(static fn (array $v): array => ['id' => $v['id'], 'view' => $v['view']], $views), (array) $config['cameras']))->snapshot();
        $guide = ($config['master']['layout_guide'] ?? false) === true;
        $snapshot = [
            'execution' => ModelSheetService::execution(),
            'design_phase' => ['id' => (string) $designPhase->id, 'revision' => (int) $designPhase->revision, 'sha256' => (string) $designPhase->content_sha256],
            'qa_phase' => ['id' => (string) $qaPhase->id, 'revision' => (int) $qaPhase->revision, 'sha256' => (string) $qaPhase->content_sha256],
            'layout_sha256' => $master->layoutSha256(),
            'layout_guide' => $guide,
            'guide_sha256' => $guide ? hash('sha256', $master->guidePng()) : null,
            'policy_sha256' => self::policySha256(),
            // Giữ trong snapshot: là một phần định danh của các bộ model sheet đã mở (bộ đang chứa master và prompt QA
            // đã duyệt). Bỏ khoá này sẽ đổi định danh, panel mất bộ hiện hành.
            'expected_ratios' => self::expectedRatios((array) (self::at($design, 'data.canonical') ?? [])),
            'views' => $views,
            'facts' => $facts,
            'facts_sha256' => hash('sha256', (string) json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'blocking' => ModelSheetFacts::blocking($facts),
        ];

        $input = [
            'execution' => ModelSheetService::execution(),
            'workflow' => $workflow,
            'design_stage_id' => (string) $stage->id,
            'design_raw_sha256' => hash('sha256', (string) $stage->raw_response),
            'design_canonical_hash' => $canonicalHash,
            'design_phase_id' => (string) $designPhase->id,
            'qa_phase_id' => (string) $qaPhase->id,
            'qa_phase_revision' => (int) $qaPhase->revision,
            'qa_prompt_sha256' => (string) $qaPhase->content_sha256,
            'layout_sha256' => $snapshot['layout_sha256'],
            'config_sha256' => hash('sha256', (string) json_encode(array_diff_key($snapshot, array_flip(['execution'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];

        return [$stage, $input, $snapshot];
    }

    /**
     * @param  array<string, mixed>  $design  the decoded moto design answer that passed its check
     * @return array{0: VideoPlanningStage, 1: array<string, mixed>, 2: array<string, mixed>} the design stage, the set input and the set snapshot with the prompt written from the design
     */
    private static function motoSource(VideoPlanningStage $stage, array $design, string $designHash, AiPhase $designPhase): array
    {
        // A design of seven stages (moto-design-v3) or of the finished motorcycle alone (moto-design-v4) is themed like moto-design-v2; its model sheet reads no build state.
        $themed = in_array(self::at($design, 'format'), [MotoContract::DESIGN_FORMAT_V2, MotoContract::DESIGN_FORMAT_V3, MotoContract::DESIGN_FORMAT_V4], true);
        $config = MotoSheetPrompt::config($themed);
        $master = ModelSheetMasters::master(MotoContract::WORKFLOW);
        $data = (array) self::at($design, 'data');
        $views = MotoSheetPrompt::panelViews($data, $config, $master);
        $pinned = ModelSheetQaService::fixedRules(['views' => $views, 'layout_guide' => false], $config);
        ['prompt' => $prompt, 'sources' => $sources] = MotoSheetPrompt::composed($data, $config, $pinned, $themed);
        $snapshot = ($themed ? ['themed' => true] : []) + [
            'execution' => ModelSheetService::execution(MotoContract::WORKFLOW),
            'prompt_version' => $themed ? MotoSheetPrompt::VERSION_THEMED : MotoSheetPrompt::VERSION,
            'design_phase' => ['id' => (string) $designPhase->id, 'revision' => (int) $designPhase->revision, 'sha256' => (string) $designPhase->content_sha256],
            'layout_sha256' => $master->layoutSha256(),
            'layout_guide' => false,
            'guide_sha256' => null,
            'policy_sha256' => self::policySha256(MotoContract::WORKFLOW, $themed),
            'views' => $views,
            'final_prompt' => $prompt,
            'prompt_sha256' => hash('sha256', $prompt),
            'blocking' => MotoSheetPrompt::problems($data, $pinned, $prompt, $sources),
        ];
        $input = [
            'execution' => $snapshot['execution'],
            'workflow' => MotoContract::WORKFLOW,
            'design_stage_id' => (string) $stage->id,
            'design_raw_sha256' => hash('sha256', (string) $stage->raw_response),
            'design_canonical_hash' => $designHash,
            'design_phase_id' => (string) $designPhase->id,
            'design_phase_revision' => (int) $designPhase->revision,
            'layout_sha256' => $snapshot['layout_sha256'],
            'config_sha256' => hash('sha256', (string) json_encode(array_diff_key($snapshot, array_flip(['execution'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];

        return [$stage, $input, $snapshot];
    }

    /**
     * Tỉ lệ cạnh dài/cạnh ngắn của khung bao tàu theo thiết kế. Chỉ còn nằm trong snapshot để giữ định danh các bộ model
     * sheet đã mở; không đổi cách tính (đổi là đổi định danh bộ).
     *
     * @param  array<string, mixed>  $canonical
     * @return array<string, float>
     */
    private static function expectedRatios(array $canonical): array
    {
        $number = static fn (mixed $value): ?float => is_int($value) || is_float($value) ? (float) $value : null;
        $loa = $number($canonical['dimensions']['loa']['value'] ?? null);
        $beam = $number($canonical['dimensions']['beam']['value'] ?? null);
        $draft = $number($canonical['dimensions']['draft']['value'] ?? null);
        $tops = array_filter(array_map(static fn (mixed $point): ?float => is_array($point) ? $number($point[1] ?? null) : null, (array) ($canonical['profile_curve'] ?? [])), static fn (?float $z): bool => $z !== null);
        $height = $tops === [] || $draft === null ? null : max($tops) + $draft;
        $ratio = static fn (?float $a, ?float $b): ?float => $a === null || $b === null || min($a, $b) <= 0 ? null : max($a, $b) / min($a, $b);

        return array_filter([
            'MS1' => $ratio($loa, $height),
            'MS4' => $ratio($beam, $height),
            'MS5' => $ratio($beam, $height),
            'MS6' => $ratio($loa, $beam),
        ], static fn (?float $value): bool => $value !== null);
    }

    /**
     * Phiên bản chính sách đầu vào Sonnet (camera, bố cục, quy tắc, trình bày, phiên bản chỉ mục, thông điệp và schema
     * đầu ra). Thay vì so nguyên văn bảng camera trong prompt Phase 3.
     */
    public static function policySha256(?string $workflow = null, bool $themed = false, ?int $pinnedMaxChars = null): string
    {
        if (MotoContract::is($workflow)) {
            $config = MotoSheetPrompt::config($themed);

            // The length limit says how long a prompt may be, not what the image shows: it stays out of the hash. A set opened while it was part of the hash is recognised by the limit it was pinned with.
            return hash('sha256', (string) json_encode([
                'views' => $config['views'],
                'cameras' => $config['cameras'],
                'camera_convention' => $config['camera_convention'],
                'prompt' => array_diff_key((array) $config['master']['prompt'], ['max_chars' => true]) + ($pinnedMaxChars === null ? [] : ['max_chars' => $pinnedMaxChars]),
                'occlusion' => $config['occlusion'],
                'suffix' => $config['suffix'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $config = (array) config('video.superyacht.model_sheet');

        return hash('sha256', (string) json_encode([
            'views' => $config['views'],
            'cameras' => $config['cameras'],
            'camera_convention' => $config['camera_convention'],
            'prompt' => $config['master']['prompt'],
            'occlusion' => $config['occlusion'],
            'suffix' => $config['suffix'],
            'facts' => ModelSheetFacts::VERSION,
            'message' => ModelSheetQaService::MESSAGE_VERSION,
            'schema' => ModelSheetQaSchema::sha256(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param  array<string, mixed>  $design */
    public static function at(array $design, string $path): mixed
    {
        $node = $design;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }

            $node = $node[$segment];
        }

        return $node;
    }
}
