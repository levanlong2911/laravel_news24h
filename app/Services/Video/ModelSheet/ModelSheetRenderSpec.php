<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Enums\ImageModel;
use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use App\Enums\ImageVariations;
use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Services\Video\PlanningStageStore;
use App\Video\Media\MediaModelRegistry;
use App\Video\Moto\MotoContract;
use RuntimeException;

/**
 * What one Render of a model-sheet master sends: the model, size, quality and number of images the person may choose,
 * the frozen spec of the render, and the confirmation that this exact prompt is the one sent.
 */
final class ModelSheetRenderSpec
{
    public function __construct(
        private readonly MediaModelRegistry $registry,
        private readonly PlanningStageStore $stageStore,
    ) {}

    /**
     * Kích thước và số ảnh cố định theo config master; người dùng chỉ chọn model và quality.
     *
     * @param  array{model: string, quality: string}  $choice
     * @param  string  $workflow  the workflow of the set
     * @return array{entry: array<string, mixed>, size: ImageSize, quality: ImageQuality, variations: ImageVariations}
     */
    public function settings(array $choice, string $workflow): array
    {
        $config = (array) config(MotoContract::is($workflow) ? 'video.moto.model_sheet.master' : 'video.superyacht.model_sheet.master');
        $entry = $this->registry->find(ModelSheetService::TASK, 'openai:'.$choice['model']) ?? throw new RuntimeException("Model {$choice['model']} không dùng được cho model sheet.");
        $model = ImageModel::tryFrom($choice['model']) ?? throw new RuntimeException("Model {$choice['model']} không có trong ImageModel.");
        $size = ImageSize::tryFrom((string) $config['size']);
        $quality = ImageQuality::tryFrom($choice['quality']);
        $variations = ImageVariations::tryFrom((int) $config['variations']);

        if ($size === null || ! in_array($size->value, $entry['controls']['sizes'], true)) {
            throw new RuntimeException("Size {$config['size']} không dùng được với {$entry['label']}.");
        }

        if ($quality === null || ! $model->supports($quality)) {
            throw new RuntimeException("Quality {$choice['quality']} không dùng được với {$entry['label']}.");
        }

        if ($variations === null || $variations->value > (int) $entry['max_variations']) {
            throw new RuntimeException("{$config['variations']} ảnh vượt mức tối đa của {$entry['label']}.");
        }

        return ['entry' => $entry, 'size' => $size, 'quality' => $quality, 'variations' => $variations];
    }

    /**
     * Đóng băng lượt render: prompt, bố cục, thiết kế nguồn, giá (DesignImageStore).
     *
     * @param  ?string  $qaStageId  the QA stage that wrote the prompt; null when the prompt comes from a moto design
     * @param  array{entry: array<string, mixed>, size: ImageSize, quality: ImageQuality, variations: ImageVariations}  $settings
     * @return array<string, mixed>
     */
    public function spec(VideoPlanningStage $set, ?string $qaStageId, string $prompt, array $settings, string $attempt): array
    {
        $snapshot = (array) $set->output_json;

        return [
            'project_id' => (string) $set->project_id,
            'operation' => ModelSheetService::MASTER_OPERATION,
            'task' => ModelSheetService::TASK,
            'execution' => ModelSheetService::execution($set->input_json['workflow'] ?? null),
            'model_sheet_set_id' => (string) $set->id,
            'design_stage_id' => (string) $set->input_json['design_stage_id'],
            'design_canonical_hash' => (string) $set->input_json['design_canonical_hash'],
            'layout_sha256' => (string) $snapshot['layout_sha256'],
            'layout_guide' => ($snapshot['layout_guide'] ?? false) === true,
            'guide_sha256' => $snapshot['guide_sha256'] ?? null,
            'slot_index' => 0,
            'attempt' => $attempt,
            'qa_stage_id' => $qaStageId,
            'prompt' => $prompt,
            'prompt_sha256' => hash('sha256', $prompt),
            'provider' => $settings['entry']['provider'],
            'model' => $settings['entry']['model'],
            'pricing' => $settings['entry']['pricing'],
            'size' => $settings['size']->value,
            'quality' => $settings['quality']->value,
            'variations' => $settings['variations']->value,
            'aspect_ratio' => null,
            'image_size' => null,
        ];
    }

    /**
     * Người dùng xác nhận Render = chấp nhận gửi đúng prompt này (MODEL_SHEET_PROMPT_APPROVAL).
     *
     * @param  array<string, string>  $source  the stage the prompt comes from: qa_stage_id, or design_stage_id for a moto design
     */
    public function approvePrompt(string $projectId, array $source, string $promptSha256, string $creator): void
    {
        [$stage, $token, $reason] = $this->stageStore->claimProjectStage($projectId, PlanningStageName::MODEL_SHEET_PROMPT_APPROVAL, [
            'execution' => ModelSheetService::PROMPT_APPROVAL_EXECUTION,
            ...$source,
            'prompt_sha256' => $promptSha256,
        ]);

        if ($token !== null) {
            $this->stageStore->finishSucceeded((string) $stage->id, $token, '', ['approved_by' => $creator, 'approved_at' => now()->toIso8601String()]);
        } elseif ($reason !== 'already_succeeded') {
            throw new RuntimeException('Không ghi được xác nhận prompt ('.$reason.').');
        }
    }
}
