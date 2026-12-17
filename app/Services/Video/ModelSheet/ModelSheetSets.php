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
use App\Services\Video\PlanningStageStore;
use App\Video\Llm\JsonAnswer;
use App\Video\ModelSheet\ModelSheetMaster;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDesign;
use App\Video\Moto\MotoDesignCheck;
use App\Video\Moto\MotoSheetPrompt;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The model-sheet set a project renders now: the open one, opened from its current design when there is none, and
 * whether it still matches the layout, the policy and the prompt of today — what stops a render or a QA run.
 */
final class ModelSheetSets
{
    /** @var int the prompt length limit every moto set was pinned with while the limit was part of its policy hash */
    private const MOTO_PINNED_MAX_CHARS = 27000;

    public function __construct(
        private readonly ModelSheetSource $source,
        private readonly PlanningStageStore $stageStore,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /**
     * @return array{0: ?VideoPlanningStage, 1: ?string} the set the project renders now, opened from its current design when needed, or why there is none. Every caller renders, checks, approves or sends with the set, so a retired workflow gets none and nothing runs
     */
    public function activeSet(string $projectId, ?\Closure $refuse = null): array
    {
        try {
            [, $input, $snapshot] = $this->source->source($projectId);
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        if (! MotoContract::is($input['workflow'] ?? null)) {
            return [null, RetiredWorkflow::message((string) ($input['workflow'] ?? ''))];
        }

        if (($kept = $this->setApartByLimit($projectId, $input, $snapshot)) !== null) {
            if ($refuse === null) {
                return [$kept, null];
            }

            if (($problem = $refuse($kept)) !== null) {
                return [null, $problem];
            }

            return $this->underProjectLock($projectId, fn (): bool => $this->sourceKept($projectId, $input)) ? [$kept, null] : [null, ModelSheetService::SOURCE_MOVED];
        }

        $checked = null;

        if ($refuse !== null) {
            $checked = $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::MODEL_SHEET, $input) ?? self::unsaved($projectId, $input, $snapshot);

            if (($problem = $refuse($checked)) !== null) {
                return [null, $problem];
            }
        }

        [$stage, $token, $reason] = $this->stageStore->claimProjectStage($projectId, PlanningStageName::MODEL_SHEET, $input, refuse: $refuse === null ? null : fn (): bool => ! $this->sourceKept($projectId, $input));

        if ($token === null) {
            return match (true) {
                $reason === 'already_succeeded' && $stage !== null => $checked?->exists === true && (string) $checked->id === (string) $stage->id ? [$stage, null] : self::accepted($stage, $refuse),
                $reason === 'refused' => [null, ModelSheetService::SOURCE_MOVED],
                default => [null, 'Không mở được bộ model sheet ('.$reason.').'],
            };
        }

        return $this->stageStore->finishSucceeded((string) $stage->id, $token, '', $snapshot)
            ? [$this->stages->findStageWithSnapshot((string) $stage->id), null]
            : [null, 'Lượt mở bộ model sheet bị giành mất khi lưu — tải lại trang.'];
    }

    /**
     * @return array{0: ?VideoPlanningStage, 1: ?string} what activeSet() would answer, read only: the stored set it would reuse, else the set it would open, composed in memory and never saved (no id), else why there is none. A project of a retired workflow gets the set it already opened for its current design
     */
    public function previewSet(string $projectId, bool $fresh = false): array
    {
        try {
            [, $input, $snapshot] = $this->source->source($projectId, $fresh);
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        if (! MotoContract::is($input['workflow'] ?? null)) {
            // A retired workflow opens no set and sends none. Chỉ đọc lịch sử: its set is the one already stored for this
            // input, else the last set it stored under any execution, shown as it was kept.
            $kept = $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::MODEL_SHEET, $input) ?? $this->stages->findLatestSucceededStageOfKindWithSnapshot($projectId, PlanningStageName::MODEL_SHEET);

            return $kept !== null ? [$kept, null] : [null, RetiredWorkflow::message((string) ($input['workflow'] ?? ''))];
        }

        if (($kept = $this->setApartByLimit($projectId, $input, $snapshot)) !== null) {
            return [$kept, null];
        }

        if ($this->stages->findOpenStages($projectId, PlanningStageName::MODEL_SHEET)->contains(static fn (VideoPlanningStage $stage): bool => PlanningStageStore::isLive($stage))) {
            return [null, 'Không mở được bộ model sheet (claimed_by_other).'];
        }

        return [$this->stageStore->latestSucceededForInput($projectId, PlanningStageName::MODEL_SHEET, $input) ?? self::unsaved($projectId, $input, $snapshot), null];
    }

    public function existingSet(string $projectId, bool $fresh = false): array
    {
        [$set, $error] = $this->previewSet($projectId, $fresh);

        return match (true) {
            $set === null => [null, $error],
            ! MotoContract::is($set->input_json['workflow'] ?? null) => [null, RetiredWorkflow::message((string) ($set->input_json['workflow'] ?? ''))],
            ! $set->exists => [null, null],
            default => [$set, null],
        };
    }

    private function underProjectLock(string $projectId, \Closure $check): bool
    {
        return DB::transaction(function () use ($projectId, $check): bool {
            $this->projects->lockProject($projectId);

            return $check();
        });
    }

    private static function unsaved(string $projectId, array $input, array $snapshot): VideoPlanningStage
    {
        return (new VideoPlanningStage)->forceFill([
            'project_id' => $projectId,
            'stage' => PlanningStageName::MODEL_SHEET->value,
            'status' => VideoPlanningStageStatus::SUCCEEDED->value,
            'input_json' => $input,
            'output_json' => $snapshot,
        ]);
    }

    private static function accepted(VideoPlanningStage $set, ?\Closure $refuse): array
    {
        $problem = $refuse === null ? null : $refuse($set);

        return $problem === null ? [$set, null] : [null, $problem];
    }

    private function sourceKept(string $projectId, array $input): bool
    {
        try {
            [, $current] = $this->source->source($projectId, true);
        } catch (RuntimeException) {
            return false;
        }

        return $this->stageStore->inputHash($current) === $this->stageStore->inputHash($input);
    }

    /** @throws RuntimeException when the project has no set it may send to QA */
    public function qaSet(string $projectId): VideoPlanningStage
    {
        [$set, $error] = $this->existingSet($projectId);

        if ($set === null && $error !== null) {
            throw new RuntimeException($error);
        }

        if ($set === null || MotoContract::is($set->input_json['workflow'] ?? null)) {
            throw new RuntimeException('Model sheet của xe dùng prompt ghép từ bản thiết kế đã kiểm — không có bước QA.');
        }

        if (($problem = $this->compatibilityError((array) $set->output_json)) !== null) {
            throw new RuntimeException($problem);
        }

        return $set;
    }

    public function currentSet(string $projectId): ?VideoPlanningStage
    {
        return $this->stages->findLatestModelSheetSet($projectId, [ModelSheetService::execution(), ModelSheetService::execution(MotoContract::WORKFLOW)]);
    }

    /**
     * Kiểm theo phiên bản: bố cục, chính sách ghép (camera, quy tắc, trình bày, schema/compiler) và prompt QA đã chốt.
     * Không so nguyên văn bảng camera/câu nền trong prompt Phase 3.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function compatibilityError(array $snapshot): ?string
    {
        if (($snapshot['execution'] ?? null) === ModelSheetService::execution(MotoContract::WORKFLOW)) {
            return self::motoCompatibilityError($snapshot);
        }

        $master = ModelSheetMaster::fromConfig();

        if (($snapshot['execution'] ?? null) !== ModelSheetService::execution()) {
            return 'Bộ model sheet này thuộc execution '.($snapshot['execution'] ?? '?').', không phải '.ModelSheetService::execution().' — chỉ xem, không render.';
        }

        if (($snapshot['layout_sha256'] ?? null) !== $master->layoutSha256()) {
            return 'Bố cục master trong config đã đổi so với lúc mở bộ model sheet.';
        }

        if (($snapshot['policy_sha256'] ?? null) !== ModelSheetSource::policySha256()) {
            return 'Camera, quy tắc hoặc phiên bản bộ ghép đã đổi so với lúc mở bộ model sheet.';
        }

        $ids = array_column((array) ($snapshot['views'] ?? []), 'id');

        if ($ids !== array_column($master->cells(), 'id')) {
            return 'Danh sách góc của bộ ('.implode(', ', $ids).') không khớp bố cục master.';
        }

        foreach ($ids as $id) {
            if ((array) config('video.superyacht.model_sheet.cameras.'.$id, []) === []) {
                return "Config model sheet thiếu thông số camera của {$id}.";
            }
        }

        $phase = $this->phases->findPhase($snapshot['qa_phase']['id'] ?? null);

        if ($phase === null || $phase->status !== AiPhase::PUBLISHED || (string) $phase->content_sha256 !== (string) ($snapshot['qa_phase']['sha256'] ?? '')) {
            return 'Prompt QA model sheet mà bộ chốt không còn khớp hash.';
        }

        return ModelSheetQaService::contractProblem($phase);
    }

    /**
     * @param  array<string, mixed>  $snapshot  a moto set
     * @return bool whether the cameras, the rules and the presentation the set was opened with are the ones of today: its hash is today's, or today's with the length limit every earlier set was pinned with
     */
    private static function motoPolicyKept(array $snapshot): bool
    {
        $themed = ($snapshot['themed'] ?? false) === true;

        return in_array($snapshot['policy_sha256'] ?? null, [
            ModelSheetSource::policySha256(MotoContract::WORKFLOW, $themed),
            ModelSheetSource::policySha256(MotoContract::WORKFLOW, $themed, self::MOTO_PINNED_MAX_CHARS),
        ], true);
    }

    /**
     * @param  array<string, mixed>  $input  the input of the moto set composed now
     * @param  array<string, mixed>  $snapshot  its snapshot
     * @return ?VideoPlanningStage the open set of the project when it shows the same image as the one composed now: the same design, prompt, views, layout and image rules, apart only by the length limit and what that limit alone reports
     */
    private function setApartByLimit(string $projectId, array $input, array $snapshot): ?VideoPlanningStage
    {
        $set = $this->currentSet($projectId);

        if ($set === null || ($snapshot['execution'] ?? null) !== ModelSheetService::execution(MotoContract::WORKFLOW)) {
            return null;
        }

        $kept = (array) $set->output_json;
        $image = static fn (array $side): string => CanonicalJson::hash(array_diff_key($side, ['policy_sha256' => true, 'blocking' => true, 'config_sha256' => true]));
        $beyondLength = static fn (array $side): array => array_values(array_filter((array) ($side['blocking'] ?? []), static fn (mixed $problem): bool => ! str_contains((string) $problem, MotoDesignCheck::LENGTH_ISSUE)));

        return $image(array_intersect_key((array) $set->input_json, $input)) === $image($input)
            && $image($kept) === $image($snapshot)
            && self::motoPolicyKept($kept)
            && $beyondLength($kept) === $beyondLength($snapshot)
                ? $set
                : null;
    }

    /**
     * @return list<string> what stops a render of this set now. A moto set is checked again against the design it pinned and the limits of today, so a limit that moved since the set was opened is the one applied; what the set recorded when it was opened stays as it is
     */
    public function blockingNow(VideoPlanningStage $set): array
    {
        $snapshot = (array) $set->output_json;

        if (! MotoContract::is((string) ($set->input_json['workflow'] ?? ''))) {
            return array_values((array) ($snapshot['blocking'] ?? []));
        }

        $design = $this->stages->findStageForProject((string) $set->project_id, $set->input_json['design_stage_id'] ?? null);
        $raw = (string) ($design?->raw_response ?? '');
        $designInput = is_array($design?->input_json) ? $design->input_json : [];

        try {
            $answer = MotoDesign::decodedRows($raw, $designInput) ?? JsonAnswer::object($raw);
        } catch (RuntimeException $exception) {
            return ['Không đọc được bản thiết kế nguồn của bộ model sheet này: '.$exception->getMessage()];
        }

        $data = $answer['data'] ?? null;

        if (! is_array($data)) {
            return ['Không đọc được bản thiết kế nguồn của bộ model sheet này.'];
        }

        $themed = ($snapshot['themed'] ?? false) === true;
        $config = MotoSheetPrompt::config($themed);
        $pinned = ModelSheetQaService::fixedRules(['views' => (array) ($snapshot['views'] ?? []), 'layout_guide' => false], $config);

        return MotoSheetPrompt::problems($data, $pinned, (string) ($snapshot['final_prompt'] ?? ''), MotoSheetPrompt::composed($data, $config, $pinned, $themed)['sources']);
    }

    /** @param  array<string, mixed>  $snapshot  a moto set */
    private static function motoCompatibilityError(array $snapshot): ?string
    {
        $master = ModelSheetMasters::master(MotoContract::WORKFLOW);

        if (($snapshot['layout_sha256'] ?? null) !== $master->layoutSha256()) {
            return 'Bố cục master trong config đã đổi so với lúc mở bộ model sheet.';
        }

        if (! self::motoPolicyKept($snapshot)) {
            return 'Camera, quy tắc hoặc trình bày model sheet đã đổi so với lúc mở bộ này — tải lại trang để ghép prompt mới.';
        }

        $ids = array_column((array) ($snapshot['views'] ?? []), 'id');

        if ($ids !== array_column($master->cells(), 'id')) {
            return 'Danh sách góc của bộ ('.implode(', ', $ids).') không khớp bố cục master.';
        }

        foreach ($ids as $id) {
            if ((array) config('video.moto.model_sheet.cameras.'.$id, []) === []) {
                return "Config model sheet thiếu thông số camera của {$id}.";
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $snapshot */
    public function assertCompatible(array $snapshot): void
    {
        if (($error = $this->compatibilityError($snapshot)) !== null) {
            throw new RuntimeException($error.' Không gửi request.');
        }
    }
}
