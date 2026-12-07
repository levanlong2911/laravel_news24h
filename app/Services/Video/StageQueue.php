<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Jobs\Video\RunPlanningStageJob;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Video\Inspiration\ClaudeInspirationAnalyst;
use App\Video\Llm\LlmClient;
use App\Video\Llm\LlmRequest;
use App\Video\Llm\LlmUnavailable;
use App\Video\Queue\ProviderRateLimit;
use App\Video\Queue\VideoQueues;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

final class StageQueue
{
    public const SNAPSHOT_FORMAT = 'planning-request-v1';

    /** @var string a key the output of a single call may carry: the record of the run when it is not the answer of the model itself, as a text. It is stored as the raw response of a succeeded run and never kept in the output; a run that fails or loses its claim still keeps the answer the model gave */
    public const RECORD = '_record';

    /** @var string the output mode a run answered through the API in a JSON Schema (output_config.format) pins in its input; its snapshot carries that schema, and a run without the mode sends the prompt alone */
    public const API_JSON_SCHEMA = 'api_json_schema';

    /** @var list<string> the keys of the input that pin the JSON Schema of a run answered through the API */
    private const API_OUTPUT_KEYS = ['output_mode', 'output_schema_id', 'output_schema_label', 'output_template_sha256', 'output_schema_sha256', 'output_converter'];

    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly VideoPlanningStageRepositoryInterface $stages,
    ) {}

    /**
     * @param  string  $step  a key of RunPlanningStageJob::STEPS, the service a worker runs this stage with
     * @param  \Closure(): array{system: string, payload: string, prompt_version: string, settings: array{model: string, timeout_seconds: int, attempts?: int}, input: array<string, mixed>, metadata: array<string, mixed>}  $prepare  attempts is how many calls the client makes within one run, so the job lasts for all of them
     * @param  bool|\Closure(VideoPlanningStage, array<string, mixed>): bool  $force  whether a succeeded run of the same input is replaced, decided from it and the prepared run
     * @param  ?array{id: string, name: string}  $requester  who sent the run, kept on it for the worker and the page
     * @param  \Closure(VideoPlanningStage, string, array<string, mixed>, ?\Closure(\Throwable): ?array): array{0: ?VideoPlanningStage, 1: string}  $perform  calls the model for a claimed run and stores what it answered; the last argument queues a rate-limited run again
     * @param  ?\Closure(?VideoPlanningStage, string, array<string, mixed>): ?array{0: ?VideoPlanningStage, 1: string}  $refusal  the answer to a refused claim, null keeps the default one
     * @param  ?\Closure(array<string, mixed>): ?string  $guard  read under the project lock before the claim, so nothing can slip in after it; a text refuses the run with that reason
     * @param  ?\Closure(array<string, mixed>, VideoPlanningStage): void  $claimed  called inside the claim transaction, under the project lock, once the row of the new run exists: what may be stored only when a run really opens; a throw opens no run and stores nothing
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued|cached|replayed|ok|requeued, or why nothing ran
     */
    public function submit(string $step, string $projectId, PlanningStageName $name, \Closure $prepare, bool|\Closure $force, string $operationId, ?array $requester, \Closure $perform, string $label, string $log, ?\Closure $refusal = null, string $notCalled = 'Chưa gọi model: ', ?\Closure $guard = null, ?\Closure $claimed = null): array
    {
        if (! Str::isUuid($operationId)) {
            return [null, 'Mã thao tác không hợp lệ — tải lại trang.'];
        }

        $replayed = $this->replayed($projectId, $name, $operationId);

        if ($replayed !== null) {
            return self::replay($replayed);
        }

        try {
            $run = $prepare();
            $snapshot = self::snapshot($run);
        } catch (\Throwable $e) {
            Log::error("{$log}: prompt, contract or approved source unavailable, no model call made", ['project_id' => $projectId, 'exception' => $e]);

            return [null, $notCalled.$e->getMessage()];
        }

        $queued = VideoQueues::enabled();
        $jobTimeout = VideoQueues::jobTimeout((int) $run['settings']['timeout_seconds'] * max(1, (int) ($run['settings']['attempts'] ?? 1)));
        $problem = $queued ? VideoQueues::problem($jobTimeout) : null;

        if ($problem !== null) {
            return [null, 'Chưa đưa vào hàng đợi, không gọi model: '.$problem];
        }

        $refused = null;
        $push = $queued ? static fn (VideoPlanningStage $stage, string $token) => self::push($stage, $token, ProviderRateLimit::cooldownRemaining(ProviderRateLimit::ANTHROPIC, (string) $run['settings']['model'])) : null;

        [$stage, $token, $reason] = $this->stageStore->queueProjectStage(
            $projectId,
            $name,
            $run['input'],
            $force instanceof \Closure ? static fn (VideoPlanningStage $served): bool => $force($served, $run) : $force,
            array_diff_key($run['metadata'], ['payload' => true]) + ['step' => $step, 'operation_id' => $operationId, 'requested_by' => $requester, 'queued_at' => now()->toIso8601String(), 'job_timeout' => $jobTimeout],
            $snapshot,
            $claimed === null ? $push : static function (VideoPlanningStage $stage, string $token) use ($claimed, $push, $run): void {
                $claimed($run, $stage);

                if ($push !== null) {
                    $push($stage, $token);
                }
            },
            $guard === null ? null : static function () use ($guard, $run, &$refused): bool {
                $refused = $guard($run);

                return $refused !== null;
            },
        );

        if ($refused !== null) {
            return [null, $notCalled.$refused];
        }

        if ($token === null) {
            return ($refusal === null ? null : $refusal($stage, $reason, $run)) ?? $this->refused($stage, $reason, $label, $queued);
        }

        if ($queued) {
            return [$stage, 'queued'];
        }

        return $this->execute((string) $stage->id, $token, $prepare, $perform, $label, $log, $run, false, $notCalled);
    }

    /**
     * @param  \Closure(): array<string, mixed>  $prepare
     * @param  \Closure(VideoPlanningStage, string, array<string, mixed>, ?\Closure(\Throwable): ?array): array{0: ?VideoPlanningStage, 1: string}  $perform
     * @param  ?array<string, mixed>  $prepared  the run this same request prepared, so the sources are read once
     * @param  bool  $queued  false in the web request, where a rate limit fails the run instead of queueing it again
     * @return array{0: ?VideoPlanningStage, 1: string} reason ok|requeued, or why the run stopped
     */
    public function execute(string $stageId, string $token, \Closure $prepare, \Closure $perform, string $label, string $log, ?array $prepared = null, bool $queued = true, string $notCalled = 'Chưa gọi model: '): array
    {
        if (! $this->stageStore->acceptQueued($stageId, $token)) {
            return [null, "Lượt {$label} này đã bị huỷ, đã được nhận hoặc không còn — bỏ qua, không gọi model."];
        }

        $stage = $this->stages->findStageOrFail($stageId);

        if ($prepared === null) {
            try {
                $prepared = $prepare();
            } catch (\Throwable $e) {
                Log::error("{$log}: prompt, contract or approved source unavailable when the queued run started, no model call made", ['stage_id' => $stageId, 'exception' => $e]);
                $this->stageStore->finishFailed($stageId, $token, $notCalled.$e->getMessage());

                return [null, $notCalled.$e->getMessage()];
            }

            if (! hash_equals((string) $stage->input_hash, $this->stageStore->inputHash($prepared['input']))) {
                $message = 'Nguồn, prompt hoặc thiết lập đã đổi sau khi xếp hàng — không gọi model; bấm tạo lại để chạy theo nguồn mới.';
                $this->stageStore->finishFailed($stageId, $token, $message);

                return [null, $message];
            }
        }

        try {
            $run = $this->fromSnapshot($stage, $prepared);
        } catch (RuntimeException $e) {
            $this->stageStore->finishFailed($stageId, $token, $e->getMessage());

            return [null, $e->getMessage()];
        }

        if ($queued) {
            $cooldown = ProviderRateLimit::cooldownRemaining(ProviderRateLimit::ANTHROPIC, (string) $run['settings']['model']);

            if ($cooldown > 0) {
                return $this->wait($stage, $token, $run, null, $cooldown, $label, 'cooldown');
            }
        }

        return $perform($stage, $token, $run, $queued ? fn (\Throwable $e): ?array => $this->rateLimited($stage, $token, $run, $e, $label, $log) : null);
    }

    /**
     * @param  \Closure(array<string, mixed>, string): array<string, mixed>  $output  the output_json of a received answer; a throw fails the run with the answer kept
     * @return \Closure(VideoPlanningStage, string, array<string, mixed>, ?\Closure(\Throwable): ?array): array{0: ?VideoPlanningStage, 1: string} a perform that calls the model once and stores its checked answer
     */
    public function singleCall(LlmClient $llm, PlanningStageName $name, \Closure $output, string $label, string $log): \Closure
    {
        return function (VideoPlanningStage $stage, string $token, array $run, ?\Closure $rateLimited) use ($llm, $name, $output, $label, $log): array {
            $settings = $run['settings'];
            $version = (string) $run['prompt_version'];
            $stageId = (string) $stage->id;
            $usage = [];
            $usageComplete = false;
            $received = null;
            $stored = [];

            try {
                $response = $llm->complete(new LlmRequest(
                    $run['system'],
                    $run['payload'],
                    $version,
                    $settings['model'],
                    (int) $settings['max_tokens'],
                    null,
                    $settings['effort'],
                    (int) $settings['timeout_seconds'],
                    1,
                    fn (array $state): bool => $this->stageStore->recordStream($stageId, $token, $state),
                    (array) ($run['images'] ?? []),
                    self::outputSchemaOf($run),
                ));
                $usage = ClaudeInspirationAnalyst::usageOf($response, $version);
                $usageComplete = $response->usageComplete;
                $received = $response->text;

                try {
                    $stored = $output($run, $response->text) + self::apiOutputRecord((array) $run['input'], $usage);
                } catch (\Throwable $e) {
                    $rejected = $e instanceof StageAnswerRejected;
                    Log::log($rejected ? 'warning' : 'error', "{$log}: ".($rejected ? 'the received answer could not become a record' : 'the check threw on a received answer'), ['stage_id' => $stageId, 'exception' => $e]);
                    $message = $rejected ? $e->getMessage() : 'Bộ kiểm lỗi khi đọc phản hồi đã nhận: '.$e->getMessage();

                    if (! $this->stageStore->finishFailed($stageId, $token, $message, $usage, $response->text)) {
                        return [null, $message.' — '.$this->lost($stage, $name, $run, $token, $rejected ? 'answer_rejected' : 'check_threw', $message, $usage, $response->text, [], $response->usageComplete, $label, $log)];
                    }

                    return [null, $rejected
                        ? $message.' Phản hồi và usage của cú gọi này đã được lưu; không tự gọi lại model.'
                        : 'Bộ kiểm lỗi khi đọc phản hồi đã nhận — phản hồi và usage đã được lưu: '.$e->getMessage()];
                }

                $record = is_string($stored[self::RECORD] ?? null) ? $stored[self::RECORD] : $response->text;
                unset($stored[self::RECORD]);

                if (! $this->stageStore->finishSucceeded($stageId, $token, $record, $stored, $usage)) {
                    return [null, $this->lost($stage, $name, $run, $token, 'answered', 'claim_lost', $usage, $response->text, $stored, $response->usageComplete, $label, $log)];
                }

                return [$this->stages->findStage($stageId), 'ok'];
            } catch (\Throwable $e) {
                $billed = $e instanceof LlmUnavailable ? $e->billed : null;
                $queued = $usage === [] && $billed === null && $rateLimited !== null ? $rateLimited($e) : null;

                if ($queued !== null) {
                    return $queued;
                }

                Log::error("{$log}: the run failed", ['stage_id' => $stageId, 'exception' => $e]);
                $message = self::failure($e);
                $spent = $usage !== [] ? $usage : ($billed === null ? ['model' => $settings['model'], 'instruction_version' => $version] : ClaudeInspirationAnalyst::usageOf($billed, $version));

                $text = $received ?? $billed?->text ?? '';

                if (! $this->stageStore->finishFailed($stageId, $token, $message, $spent, $text, $stored)) {
                    return [null, $message.' — '.$this->lost($stage, $name, $run, $token, $received === null ? 'provider_error' : 'save_failed', $message, $spent, $text, $stored, $usage !== [] ? $usageComplete : ($billed?->usageComplete ?? false), $label, $log)];
                }

                return [null, $message];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $run  the run as it was sent
     * @param  string  $token  the claim the run was sent with and no longer holds
     * @param  string  $cause  answered|check_threw|answer_rejected|provider_error|save_failed: where the run stood when it found its claim gone
     * @param  array<string, mixed>  $usage  what the call is known to have cost
     * @param  array<string, mixed>  $output  the checked output of an answer that passed
     * @param  bool  $usageComplete  false when the usage is only what was known before the call broke
     * @return string what the user is told: the answer and its usage were kept as an attempt of their own in the history, under the run and the claim that were lost so the same attempt is never recorded or billed twice; or, plainly, that they could not be kept
     */
    private function lost(VideoPlanningStage $stage, PlanningStageName $name, array $run, string $token, string $cause, string $error, array $usage, string $raw, array $output, bool $usageComplete, string $label, string $log): string
    {
        $stageId = (string) $stage->id;

        try {
            $this->stageStore->recordOrphanAttempt(
                (string) $stage->project_id,
                $name,
                $run['input'],
                [PlanningStageStore::ORPHAN_KEY => ['cause' => $cause, 'usage_complete' => $usageComplete]],
                $stageId,
                $token,
                $error,
                $usage,
                $raw,
                $output,
            );
        } catch (\Throwable $e) {
            Log::error("{$log}: the run lost its claim and its answer and usage could not be recorded", ['stage_id' => $stageId, 'cause' => $cause, 'usage' => $usage, 'exception' => $e]);

            return "Lượt {$label} đã bị reset hoặc chạy lại trong lúc chờ model, và KHÔNG lưu được phản hồi cùng usage của cú gọi này: ".$e->getMessage().' — chi phí của nó chỉ còn trong log.';
        }

        return "Lượt {$label} đã bị reset hoặc chạy lại trong lúc chờ model — kết quả không được dùng; phản hồi và usage của cú gọi này đã được lưu thành một lượt riêng trong lịch sử".($usageComplete ? '.' : ' (usage chưa đủ, chỉ là mức tối thiểu đã biết).').' Tải lại trang rồi bấm lại nếu cần.';
    }

    /** @return string the failure text of a run, which says plainly when the provider account has run out */
    public static function failure(\Throwable $e): string
    {
        return (ProviderRateLimit::of($e)['kind'] ?? null) === ProviderRateLimit::QUOTA
            ? 'Hết hạn mức hoặc tín dụng tài khoản nhà cung cấp — cần người can thiệp, không tự thử lại: '.$e->getMessage()
            : $e->getMessage();
    }

    /** @param array<string, mixed> $run the prepared run whose system text, payload, prompt version, call settings and, for a run answered through the API in a JSON Schema, that schema a worker sends later */
    public static function snapshot(array $run): string
    {
        $system = (string) $run['system'];
        $payload = (string) $run['payload'];
        $schema = self::outputSchemaOf($run);

        return (string) json_encode([
            'format' => self::SNAPSHOT_FORMAT,
            'system' => $system,
            'system_sha256' => hash('sha256', $system),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', $payload),
            'prompt_version' => (string) $run['prompt_version'],
            'settings' => array_intersect_key($run['settings'], array_flip(['model', 'max_tokens', 'effort', 'timeout_seconds'])),
        ] + ($schema === null ? [] : [
            'output_schema' => $schema,
            'output_schema_sha256' => hash('sha256', $schema),
        ]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array{id: string, label: string, sha256: string}  $template  the schema the phase links as api_output_template, as the contract pins it
     * @param  string  $sent  the schema the run sends: the template itself, or the template filled with the source ids of the run
     * @param  ?string  $converter  the version of the code that turns the answer back into the shape the stored schema checks; null when the answer is stored as it came
     * @return array<string, string> what a run answered through the API in a JSON Schema pins in its input, so a run of the other mode, of another schema or of another converter never serves it
     */
    public static function apiOutputInput(array $template, string $sent, ?string $converter = null): array
    {
        return [
            'output_mode' => self::API_JSON_SCHEMA,
            'output_schema_id' => $template['id'],
            'output_schema_label' => $template['label'],
            'output_template_sha256' => $template['sha256'],
            'output_schema_sha256' => hash('sha256', $sent),
        ] + ($converter === null ? [] : ['output_converter' => $converter]);
    }

    /**
     * @param  array<string, mixed>  $input  the input the run pinned
     * @param  array<string, mixed>  $usage  ClaudeInspirationAnalyst::usageOf() of the answer
     * @return array{api_output?: array<string, mixed>} what a run answered through the API in a JSON Schema stores with its output: the mode, schema and converter it pinned, the provider model and why the provider stopped; empty for a run that sent the prompt alone
     */
    public static function apiOutputRecord(array $input, array $usage): array
    {
        if (($input['output_mode'] ?? null) !== self::API_JSON_SCHEMA) {
            return [];
        }

        return ['api_output' => array_intersect_key($input, array_flip(self::API_OUTPUT_KEYS)) + [
            'provider_model' => $usage['provider_model'] ?? null,
            'stop_reason' => $usage['stop_reason'] ?? null,
        ]];
    }

    /**
     * @param  array<string, mixed>  $run  a prepared run or one read back from its snapshot
     * @return ?string the JSON Schema the run sends in output_config.format; null for a run that sends the prompt alone
     *
     * @throws RuntimeException when the input pins the mode and the run holds no schema of the pinned hash, or the run holds a schema its input does not pin
     */
    public static function outputSchemaOf(array $run): ?string
    {
        $schema = is_string($run['output_schema'] ?? null) ? $run['output_schema'] : null;
        $input = (array) ($run['input'] ?? []);
        $pinned = ($input['output_mode'] ?? null) === self::API_JSON_SCHEMA;

        if ($schema === null && ! $pinned) {
            return null;
        }

        if ($schema === null || ! $pinned || ! hash_equals((string) ($input['output_schema_sha256'] ?? ''), hash('sha256', $schema))) {
            throw new RuntimeException('JSON Schema gửi API của lượt không khớp đầu vào đã ghim — không gọi model; bấm tạo lại.');
        }

        return $schema;
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what a request carrying an operation id that already ran gets back */
    public static function replay(VideoPlanningStage $stage): array
    {
        return match ($stage->status) {
            VideoPlanningStageStatus::SUCCEEDED->value => [$stage, 'replayed'],
            VideoPlanningStageStatus::PENDING->value => [$stage, 'queued'],
            VideoPlanningStageStatus::RUNNING->value => [null, 'Thao tác này đang chạy — đợi xong rồi tải lại trang.'],
            default => [null, 'Thao tác này đã chạy và lỗi: '.$stage->error_message.' — tải lại trang để thử lại.'],
        };
    }

    public static function push(VideoPlanningStage $stage, string $token, int $delay): void
    {
        $metadata = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $requester = $metadata['requested_by']['id'] ?? null;

        RunPlanningStageJob::dispatch((string) $metadata['step'], (string) $stage->id, $token, (int) $metadata['job_timeout'])
            ->onConnection(VideoQueues::CONNECTION)
            ->onQueue(VideoQueues::name(VideoQueues::API, is_string($requester) ? $requester : null))
            ->delay($delay)
            ->beforeCommit();
    }

    private function replayed(string $projectId, PlanningStageName $name, string $operationId): ?VideoPlanningStage
    {
        return $this->stages->findStageByOperation($projectId, $name, $operationId);
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} */
    private function refused(?VideoPlanningStage $stage, string $reason, string $label, bool $queued): array
    {
        return match ($reason) {
            'operation_replayed' => self::replay($stage),
            'already_succeeded' => [$stage, 'cached'],
            'claimed_by_other' => $queued ? [$stage, 'queued'] : [null, "Đang có một lượt {$label} chạy cho dự án này — đợi xong rồi thử lại."],
            default => [null, 'Không tìm thấy dự án.'],
        };
    }

    /**
     * @param  array<string, mixed>  $prepared
     * @return array<string, mixed> the run as it was prepared when it was queued, with the objects this code prepares now
     */
    private function fromSnapshot(VideoPlanningStage $stage, array $prepared): array
    {
        $raw = $this->stageStore->snapshotOf((string) $stage->id);
        $snapshot = $raw === null ? null : json_decode($raw, true);

        if (! is_array($snapshot) || ($snapshot['format'] ?? null) !== self::SNAPSHOT_FORMAT) {
            throw new RuntimeException('Lượt này không có bản chụp yêu cầu định dạng '.self::SNAPSHOT_FORMAT.' — không gọi model; bấm tạo lại.');
        }

        $input = is_array($stage->input_json) ? $stage->input_json : [];
        $metadata = PlanningStageStore::metadataOf($input);
        unset($input[PlanningStageStore::METADATA_KEY]);
        $system = (string) ($snapshot['system'] ?? '');
        $payload = (string) ($snapshot['payload'] ?? $metadata['payload'] ?? '');
        $payloadSha = (string) ($snapshot['payload_sha256'] ?? $input['payload_sha256'] ?? '');

        $schema = is_string($snapshot['output_schema'] ?? null) ? $snapshot['output_schema'] : null;

        if (! hash_equals((string) ($snapshot['system_sha256'] ?? ''), hash('sha256', $system))
            || ! hash_equals($payloadSha, hash('sha256', $payload))
            || (isset($input['payload_sha256']) && ! hash_equals((string) $input['payload_sha256'], hash('sha256', $payload)))
            || ($schema !== null && ! hash_equals((string) ($snapshot['output_schema_sha256'] ?? ''), hash('sha256', $schema)))) {
            throw new RuntimeException('Bản chụp yêu cầu không khớp mã băm đã lưu — không gọi model; bấm tạo lại.');
        }

        $run = array_replace($prepared, [
            'system' => $system,
            'payload' => $payload,
            'prompt_version' => (string) $snapshot['prompt_version'],
            'settings' => (array) $snapshot['settings'] + (array) ($prepared['settings'] ?? []),
            'input' => $input,
            'metadata' => $metadata,
            'output_schema' => $schema,
        ]);
        self::outputSchemaOf($run);

        return $run;
    }

    /** @return ?array{0: ?VideoPlanningStage, 1: string} the run queued again when the provider refused it for its rate limit before billing, null for every other failure */
    private function rateLimited(VideoPlanningStage $stage, string $token, array $run, \Throwable $e, string $label, string $log): ?array
    {
        $refusal = ProviderRateLimit::of($e);

        if ($refusal === null || $refusal['kind'] !== ProviderRateLimit::RATE_LIMIT) {
            return null;
        }

        Log::warning("{$log}: the provider limited the rate, the run waits in the queue", ['stage_id' => (string) $stage->id, 'retry_after' => $refusal['retry_after']]);

        return $this->wait($stage, $token, $run, $refusal['retry_after'], 0, $label, ProviderRateLimit::RATE_LIMIT, $e->getMessage());
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    private function wait(VideoPlanningStage $stage, string $token, array $run, ?int $retryAfter, int $cooldown, string $label, string $reason, string $detail = ''): array
    {
        $stageId = (string) $stage->id;
        $model = (string) $run['settings']['model'];
        $previous = is_array($run['metadata']['retry'] ?? null) ? $run['metadata']['retry'] : [];
        $attempt = (int) ($previous['attempts'] ?? 0) + 1;
        $firstAt = (int) ($previous['first_at'] ?? time());
        $maxWait = (int) config('video.async.rate_limit.max_wait_seconds');
        $delay = ProviderRateLimit::delay($retryAfter, $attempt, max($cooldown, ProviderRateLimit::cooldownRemaining(ProviderRateLimit::ANTHROPIC, $model)));

        if ($reason === ProviderRateLimit::RATE_LIMIT) {
            ProviderRateLimit::coolDown(ProviderRateLimit::ANTHROPIC, $model, $delay);
        }

        if (time() + $delay > $firstAt + $maxWait) {
            $message = "Nhà cung cấp vẫn giới hạn tốc độ sau {$attempt} lần chờ — hết thời hạn chờ ".intdiv($maxWait, 60).' phút, không gửi lại. Bấm tạo lại sau.'.($detail === '' ? '' : ' '.$detail);
            $this->stageStore->finishFailed($stageId, $token, $message);

            return [null, $message];
        }

        $retry = [
            'attempts' => $attempt,
            'first_at' => $firstAt,
            'deadline_at' => $firstAt + $maxWait,
            'reason' => $reason,
            'retry_at' => time() + $delay,
            'detail' => mb_substr($detail, 0, 300),
        ];

        return $this->stageStore->requeue($stageId, $token, $retry, static fn (string $next) => self::push($stage, $next, $delay))
            ? [$stage, 'requeued']
            : [null, "Lượt {$label} không còn giữ quyền chạy — không xếp hàng lại."];
    }
}
