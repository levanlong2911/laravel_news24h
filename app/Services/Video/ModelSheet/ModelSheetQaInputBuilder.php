<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Video\Concept\Claude\AnthropicStructuredOutputClient;
use App\Video\Llm\JsonAnswer;
use App\Video\ModelSheet\ModelSheetQaSchema;
use App\Video\Moto\MotoDesign;
use RuntimeException;

/**
 * What one QA run of a model-sheet set is prepared from: the QA prompt the set pinned, the design it was opened from,
 * the message code composes and the input that names the run. Reads only; no model is called.
 */
final class ModelSheetQaInputBuilder
{
    public function __construct(
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly AiPhaseRepositoryInterface $phases,
    ) {}

    /**
     * Đầu vào QA của một bộ model sheet: mọi thứ ảnh hưởng kết quả.
     *
     * @return array<string, mixed>
     */
    public function input(VideoPlanningStage $set): array
    {
        $config = (array) config('video.superyacht.model_sheet.qa');
        $snapshot = (array) $set->output_json;

        return [
            'execution' => (string) $config['execution'],
            'model_sheet_set_id' => (string) $set->id,
            'facts_sha256' => (string) $snapshot['facts_sha256'],
            'qa_phase_id' => (string) $snapshot['qa_phase']['id'],
            'qa_phase_revision' => (int) $snapshot['qa_phase']['revision'],
            'qa_prompt_sha256' => (string) $snapshot['qa_phase']['sha256'],
            'message_version' => ModelSheetQaService::MESSAGE_VERSION,
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'max_tokens' => (int) $config['max_tokens'],
            'schema_transport' => ModelSheetQaService::transport(),
            'schema_sha256' => ModelSheetQaSchema::sha256(),
            'structure_check' => ModelSheetQaSchema::VERSION,
        ];
    }

    /** @return array{system: string, payload: string, prompt_version: string, settings: array<string, mixed>, input: array<string, mixed>, metadata: array<string, mixed>, set: VideoPlanningStage, client: AnthropicStructuredOutputClient} */
    public function build(VideoPlanningStage $set): array
    {
        $phase = $this->phase($set);
        $design = $this->source($set);
        $client = app('video.model_sheet_qa.client');
        $snapshot = (array) $set->output_json;

        if (($snapshot['blocking'] ?? []) !== []) {
            throw new RuntimeException(implode(' ', (array) $snapshot['blocking']));
        }

        $config = (array) config('video.superyacht.model_sheet.qa');

        return [
            'system' => ModelSheetQaService::system($phase),
            'payload' => ModelSheetQaService::message($snapshot, $design),
            'prompt_version' => 'spec-v6.3-'.$phase->phase_code.'@rev'.$phase->revision,
            'settings' => ['model' => (string) $config['model'], 'max_tokens' => (int) $config['max_tokens'], 'effort' => (string) $config['effort'], 'timeout_seconds' => (int) $config['timeout_seconds']],
            'input' => $this->input($set),
            'metadata' => [],
            'set' => $set,
            'client' => $client,
        ];
    }

    /**
     * Bản thiết kế nguồn của bộ, kiểm đúng bản mà bộ đã chốt (raw JSON hash).
     *
     * @return array<string, mixed>
     */
    public function source(VideoPlanningStage $set): array
    {
        $designStage = $this->stages->findStageForProjectWithSnapshot((string) $set->project_id, $set->input_json['design_stage_id'] ?? null)
            ?? throw new RuntimeException('Không tìm thấy bản thiết kế nguồn của bộ model sheet.');
        $raw = (string) $designStage->raw_response;

        if (! hash_equals((string) ($set->input_json['design_raw_sha256'] ?? ''), hash('sha256', $raw))) {
            throw new RuntimeException('Bản thiết kế nguồn đã khác bản bộ model sheet chốt.');
        }

        return MotoDesign::decodedRows($raw, is_array($designStage->input_json) ? $designStage->input_json : [])
            ?? JsonAnswer::object($raw)
            ?? throw new RuntimeException('Không đọc được JSON bản thiết kế nguồn.');
    }

    private function phase(VideoPlanningStage $set): AiPhase
    {
        $ref = (array) (($set->output_json ?? [])['qa_phase'] ?? []);
        $phase = $this->phases->findPhase($ref['id'] ?? null) ?? throw new RuntimeException('Không tìm thấy prompt QA model sheet mà bộ đã chốt.');

        if ($phase->status !== AiPhase::PUBLISHED || ! hash_equals((string) ($ref['sha256'] ?? ''), (string) $phase->content_sha256)
            || ! hash_equals((string) $phase->content_sha256, hash('sha256', (string) $phase->prompt_content))) {
            throw new RuntimeException('Prompt QA model sheet không còn khớp hash bộ đã chốt.');
        }

        if (($problem = ModelSheetQaService::contractProblem($phase)) !== null) {
            throw new RuntimeException($problem);
        }

        return $phase;
    }
}
