<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\StageQueue;
use App\Video\ModelSheet\ModelSheetQaSchema;

/**
 * Prompt model sheet bằng Sonnet 5.5 (stage MODEL_SHEET_PROMPT): Sonnet đọc bản thiết kế đầy đủ một lần cùng bản nháp,
 * chỉ mục, camera và quy tắc cố định, viết toàn bộ `final_prompt` và tự kiểm.
 *
 * Chỉ chạy khi người dùng bấm. Code chỉ kiểm kỹ thuật (đọc được, đúng cấu trúc, prompt không rỗng; phản hồi bị cắt do
 * hết token là lỗi của client) rồi lưu nguyên văn prompt, ghi chú, usage và hash — không ghép, không nối thêm, không viết
 * lại, không chấm chất lượng nội dung. Một kết quả đạt được dùng lại cho mọi lần render của cùng bộ model sheet; đổi
 * nguồn (thiết kế, prompt QA, schema, model) là đầu vào mới.
 *
 * The run goes through StageQueue the same way Phase 1–3 do: the steps it calls are the named methods of a
 * ModelSheetQaSubmission made for the run; a queued run is prepared again by ModelSheetQaQueuedRun; the run is prepared
 * by ModelSheetQaInputBuilder and the model is called and read by ModelSheetQaAnswer.
 */
final class ModelSheetQaService
{
    public const MESSAGE_VERSION = 'model-sheet-qa-message-v2';

    private const LABEL = 'QA model sheet';

    private const LOG = 'model sheet qa';

    private const NOT_CALLED = 'Chưa gọi Sonnet: ';

    public function __construct(
        private readonly StageQueue $stageQueue,
        private readonly PlanningStageStore $stageStore,
        private readonly ModelSheetQaInputBuilder $inputs,
        private readonly ModelSheetQaAnswer $answers,
    ) {}

    /**
     * Đầu vào QA của một bộ model sheet: mọi thứ ảnh hưởng kết quả.
     *
     * @return array<string, mixed>
     */
    public function input(VideoPlanningStage $set): array
    {
        return $this->inputs->input($set);
    }

    /** prompt-json (mặc định): schema trong prompt, máy chủ kiểm bằng Opis; api-grammar: ép grammar ở API (thử nghiệm). */
    public static function transport(): string
    {
        return self::enforced() ? 'api-grammar' : 'prompt-json';
    }

    public static function enforced(): bool
    {
        return (bool) config('video.superyacht.model_sheet.qa.enforce_schema');
    }

    /**
     * Prompt hệ thống: prompt QA của DB; khi API không ép grammar thì nối thêm schema đầu ra (một nguồn:
     * ModelSheetQaSchema::SCHEMA) để model trả đúng khung, máy chủ kiểm lại.
     */
    public static function system(AiPhase $phase): string
    {
        $prompt = (string) $phase->prompt_content;

        return self::enforced() ? $prompt : rtrim($prompt)."

### Output JSON Schema

Return exactly one JSON object, with no text or code fence around it, that validates against this JSON Schema (".ModelSheetQaSchema::OUTPUT."):

"
            .json_encode(ModelSheetQaSchema::SCHEMA, JSON_UNESCAPED_SLASHES)."
";
    }

    /** Lượt QA mới nhất của đúng đầu vào (mọi trạng thái), hoặc null. */
    public function current(string $projectId, VideoPlanningStage $set): ?VideoPlanningStage
    {
        [$latest, $matches] = $this->stageStore->latestStageForProject($projectId, PlanningStageName::MODEL_SHEET_PROMPT, $this->input($set), skipOrphans: true);

        if ($matches) {
            return $latest;
        }

        return $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::MODEL_SHEET_PROMPT, $this->input($set));
    }

    public static function ready(?VideoPlanningStage $stage): bool
    {
        return $stage !== null
            && $stage->status === VideoPlanningStageStatus::SUCCEEDED->value
            && ($stage->output_json['ready'] ?? false) === true
            && is_string($stage->output_json['final_prompt'] ?? null)
            && trim($stage->output_json['final_prompt']) !== '';
    }

    /**
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @return array{0: ?VideoPlanningStage, 1: string} reason: ready|not_ready|cached|queued|...
     */
    public function run(string $projectId, VideoPlanningStage $set, bool $retry, string $operationId, ?array $requester = null): array
    {
        $submission = new ModelSheetQaSubmission($set, $retry, $this->inputs);

        return $this->stageQueue->submit(
            step: ModelSheetService::QA_STEP,
            projectId: $projectId,
            name: PlanningStageName::MODEL_SHEET_PROMPT,
            prepare: $submission->prepare(...),
            force: $submission->shouldReplaceStoredRun(...),
            operationId: $operationId,
            requester: $requester,
            perform: $this->answers->perform(...),
            label: self::LABEL,
            log: self::LOG,
            refusal: $submission->answerRefusedClaim(...),
            notCalled: self::NOT_CALLED,
        );
    }

    /**
     * @param  \Closure(): VideoPlanningStage  $currentSet  the set the project would send to QA now; it throws when the project has none it may send
     * @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it
     */
    public function execute(string $stageId, string $token, \Closure $currentSet): array
    {
        $queued = new ModelSheetQaQueuedRun($currentSet, $this->inputs);

        return $this->stageQueue->execute(
            stageId: $stageId,
            token: $token,
            prepare: $queued->prepare(...),
            perform: $this->answers->perform(...),
            label: self::LABEL,
            log: self::LOG,
            notCalled: self::NOT_CALLED,
        );
    }

    /** @return array{0: bool, 1: string} reason pending when a queued run was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::MODEL_SHEET_PROMPT, 'Chưa có lượt QA model sheet nào.');
    }

    /**
     * Thông số camera đã chốt và quy ước phương vị.
     *
     * @return array{convention: string, views: array<string, array<string, mixed>>}
     */
    public static function cameras(): array
    {
        return [
            'convention' => (string) config('video.superyacht.model_sheet.camera_convention'),
            'views' => (array) config('video.superyacht.model_sheet.cameras'),
        ];
    }

    /**
     * Bố cục, khung hình, trình bày và quy tắc cố định từ config; Sonnet đưa vào prompt đúng một lần.
     *
     * @param  array<string, mixed>  $snapshot  output_json của bộ model sheet
     * @param  ?array<string, mixed>  $config  the model-sheet config of the category; the superyacht one when null
     * @return array<string, mixed>
     */
    public static function fixedRules(array $snapshot, ?array $config = null): array
    {
        $config ??= (array) config('video.superyacht.model_sheet');
        $master = (array) $config['master'];
        $text = (array) $master['prompt'];
        [$width, $height] = array_map('intval', explode('x', (string) $master['size']));
        $views = array_values((array) $snapshot['views']);
        usort($views, static fn (array $a, array $b): int => [$a['row'], $a['column']] <=> [$b['row'], $b['column']]);

        return array_filter([
            'master' => ['width' => $width, 'height' => $height, 'rows' => (int) $master['rows'], 'columns' => (int) $master['columns'], 'cell_width' => (int) $master['cell']['width'], 'cell_height' => (int) $master['cell']['height']],
            'layout' => self::fill((string) $text['layout'], [
                'width' => $width, 'height' => $height, 'rows' => $master['rows'], 'columns' => $master['columns'],
                'cell_width' => $master['cell']['width'], 'cell_height' => $master['cell']['height'],
            ]),
            'panels' => array_map(static fn (array $view): string => self::fill((string) $text['panel'], [
                'row' => $view['row'], 'column' => $view['column'],
                'x' => $view['x'], 'x_end' => $view['x'] + $view['width'], 'y' => $view['y'], 'y_end' => $view['y'] + $view['height'],
                'id' => $view['id'], 'view' => $view['view'],
            ]), $views),
            'framing' => (string) $text['framing'],
            'detail_framing' => array_map(static fn (string $id): string => self::fill((string) $text['detail_framing'], ['id' => $id]), array_values((array) $master['detail_views'])),
            'rules' => [...array_map('strval', (array) $text['rules']), (string) $config['occlusion']],
            'presentation' => (string) $text['presentation'],
            'studio' => (string) $config['suffix'],
            'layout_guide' => ($snapshot['layout_guide'] ?? false) === true ? (string) $text['guide_caption'] : null,
            'max_chars' => (int) ($text['max_chars'] ?? 0),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Thông điệp gửi Sonnet: năm nhóm đầu vào, thiết kế đầy đủ một lần.
     *
     * @param  array<string, mixed>  $snapshot  output_json của bộ model sheet
     * @param  array<string, mixed>  $design
     */
    public static function message(array $snapshot, array $design): string
    {
        $facts = (array) $snapshot['facts'];

        return (string) json_encode([
            'design_source' => $design,
            'draft' => $facts['draft'],
            'index' => $facts['index'],
            'cameras' => self::cameras(),
            'fixed_rules' => self::fixedRules($snapshot),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  AiPhase  $phase  a revision of the model sheet prompt
     * @return ?string why that prompt does not describe the message code sends or the answer code reads; checked before any model call
     */
    public static function contractProblem(AiPhase $phase): ?string
    {
        foreach (['Input format: `'.self::MESSAGE_VERSION.'`', 'Output format: `'.ModelSheetQaSchema::OUTPUT.'`'] as $marker) {
            if (! str_contains((string) $phase->prompt_content, $marker)) {
                return "Prompt {$phase->phase_code} revision {$phase->revision} không khai {$marker} mà code đang dùng — cần phát hành revision prompt tương thích trước, không gọi Sonnet.";
            }
        }

        return null;
    }

    /** @param array<string, int|string> $values */
    private static function fill(string $template, array $values): string
    {
        return strtr($template, array_combine(
            array_map(static fn (string $key): string => '{'.$key.'}', array_keys($values)),
            array_map('strval', array_values($values)),
        ));
    }
}
