<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\StageQueue;
use App\Video\Concept\Claude\AnthropicStructuredOutputClient;
use App\Video\Concept\Claude\AnthropicStructuredOutputResponse;
use App\Video\Concept\Exceptions\AnthropicRefusalException;
use App\Video\Concept\Exceptions\AnthropicRequestException;
use App\Video\Concept\Exceptions\AnthropicTruncatedOutputException;
use App\Video\ModelSheet\ModelSheetQaSchema;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One claimed QA run sent to the model and what it answered: the answer read by its fixed structure with final_prompt
 * kept verbatim (its content is never judged), the usage and price, and the run stored as succeeded or failed.
 */
final class ModelSheetQaAnswer
{
    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly VideoPlanningStageRepositoryInterface $stages,
    ) {}

    /**
     * The perform step StageQueue calls for a claimed run.
     *
     * @param  array<string, mixed>  $run  the prepared run
     * @param  ?\Closure(\Throwable): ?array  $rateLimited  queues a rate-limited run again
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    public function perform(VideoPlanningStage $stage, string $token, array $run, ?\Closure $rateLimited): array
    {
        $config = (array) config('video.superyacht.model_sheet.qa');
        $version = (string) $run['prompt_version'];
        $raw = '';
        $usage = ['model' => (string) $run['settings']['model'], 'instruction_version' => $version];
        $pricing = ['pricing' => 'unpriced', 'pricing_version' => null];
        $stageId = (string) $stage->id;

        try {
            /** @var AnthropicStructuredOutputClient $client */
            $client = $run['client'];
            $response = $client->create(
                (string) $run['settings']['model'],
                (string) $run['system'],
                [['role' => 'user', 'content' => (string) $run['payload']]],
                ModelSheetQaService::enforced() ? ModelSheetQaSchema::SCHEMA : [],
                (int) $run['settings']['max_tokens'],
                fn (array $state): bool => $this->stageStore->recordStream($stageId, $token, $state),
            );
            [$usage, $pricing] = self::accounting($response, $config, $version);
            $raw = $response->rawText;
            $output = $this->output($run['set'], $raw) + ['request_id' => $response->requestId];

            if (! $this->stageStore->finishSucceeded($stageId, $token, $raw, $output, $usage, $pricing)) {
                return [null, 'Lượt QA bị giành mất khi lưu — tải lại trang. Usage của lượt này nằm trong log.'];
            }

            return [$this->stages->findStage($stageId), $output['ready'] ? 'ready' : 'not_ready'];
        } catch (Throwable $e) {
            $queued = $raw === '' && $rateLimited !== null ? $rateLimited($e) : null;

            if ($queued !== null) {
                return $queued;
            }

            return [null, 'QA thất bại: '.$this->failed($stageId, $token, $e, $config, $version, $usage, $pricing, $raw)];
        }
    }

    /**
     * Đọc phản hồi theo cấu trúc đã chốt và giữ nguyên văn final_prompt; không kiểm nội dung.
     *
     * @return array<string, mixed>
     */
    public function output(VideoPlanningStage $set, string $raw): array
    {
        $checks = ['parse' => 'failed', 'schema' => 'skipped', 'prompt' => 'skipped'];
        $errors = [];
        $answer = null;

        [$data, $parseError] = ModelSheetQaSchema::decode($raw);

        if ($parseError !== null) {
            $errors[] = 'Đọc JSON: '.$parseError;
        } else {
            $checks['parse'] = 'passed';
            $schemaErrors = ModelSheetQaSchema::errors($data);
            $checks['schema'] = $schemaErrors === [] ? 'passed' : 'failed';
            $errors = array_map(static fn (string $e): string => 'Cấu trúc: '.$e, $schemaErrors);
        }

        if ($checks['schema'] === 'passed') {
            $answer = ['final_prompt' => (string) $data->final_prompt, 'repairs' => array_values((array) $data->repairs), 'findings' => array_values((array) $data->findings)];
            $checks['prompt'] = trim($answer['final_prompt']) === '' ? 'failed' : 'passed';

            if ($checks['prompt'] === 'failed') {
                $errors[] = 'final_prompt rỗng.';
            }
        }

        $ready = $checks['prompt'] === 'passed';
        $prompt = $ready ? $answer['final_prompt'] : null;

        return [
            'execution' => (string) config('video.superyacht.model_sheet.qa.execution'),
            'model_sheet_set_id' => (string) $set->id,
            'schema_transport' => ModelSheetQaService::transport(),
            'schema_sha256' => ModelSheetQaSchema::sha256(),
            'structure_check' => ModelSheetQaSchema::VERSION,
            'checks' => $checks + ['ready' => $ready],
            'errors' => $errors,
            'repairs' => $answer['repairs'] ?? [],
            'findings' => $answer['findings'] ?? [],
            'ready' => $ready,
            'final_prompt' => $prompt,
            'prompt_sha256' => $prompt === null ? null : hash('sha256', $prompt),
            'prompt_chars' => $prompt === null ? null : mb_strlen($prompt),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $usage
     * @param  array<string, mixed>  $pricing
     * @return string why the run failed, as it is stored on the run
     */
    private function failed(string $stageId, string $token, Throwable $e, array $config, string $version, array $usage, array $pricing, string $raw): string
    {
        Log::error('model sheet qa: the run failed', ['stage_id' => $stageId, 'exception' => $e]);
        $billed = $e instanceof AnthropicRefusalException || $e instanceof AnthropicTruncatedOutputException || $e instanceof AnthropicRequestException ? $e->response : null;

        if ($billed !== null) {
            [$usage, $pricing] = self::accounting($billed, $config, $version);
        }

        $message = StageQueue::failure($e);

        if ($billed !== null && ! $billed->usageComplete) {
            $message .= ' Chưa nhận usage cuối: đã biết '.$billed->inputTokens.' token vào và '.$billed->outputTokens.' token ra — chi phí ghi nhận $'.number_format((float) $usage['cost_usd'], 4, '.', '').' chỉ là mức tối thiểu, phí thực tế có thể cao hơn.';
        }

        if (ModelSheetQaService::enforced() && str_contains(strtolower($message), 'grammar')) {
            $message = 'Đang bật MODEL_SHEET_QA_ENFORCE_SCHEMA=true (ép grammar tại API) và Anthropic từ chối schema: '.$message.' Tắt cờ này để dùng chế độ mặc định (schema trong prompt, máy chủ kiểm bằng Opis).';
        }

        $this->stageStore->finishFailed($stageId, $token, $message, $usage, $raw !== '' ? $raw : (string) ($billed?->rawText ?? ''), ['request_id' => $billed?->requestId, 'schema_transport' => ModelSheetQaService::transport(), 'usage_complete' => $billed?->usageComplete], $pricing);

        return $message;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: array<string, mixed>, 1: array{pricing: string, pricing_version: ?string}}
     */
    private static function accounting(AnthropicStructuredOutputResponse $response, array $config, string $version): array
    {
        $rates = (array) $config['pricing'];
        $priced = str_starts_with($response->model, (string) $config['model']) && $response->inputTokens > 0;
        $cost = $priced ? round(($response->inputTokens * (float) $rates['input_usd_per_mtok'] + $response->outputTokens * (float) $rates['output_usd_per_mtok']) / 1000000, 6) : 0.0;

        return [[
            'model' => (string) $config['model'],
            'provider_model' => $response->model,
            'instruction_version' => $version,
            'tokens_in' => $response->inputTokens,
            'tokens_out' => $response->outputTokens,
            'cost_usd' => $cost,
            'request_id' => $response->requestId,
        ], ['pricing' => $priced ? 'estimated' : 'unpriced', 'pricing_version' => $priced ? (string) $rates['version'] : null]];
    }
}
