<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Models\VideoPlanningStage;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\StageAnswerRejected;
use App\Services\Video\StageQueue;
use App\Video\Llm\JsonAnswer;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDesign;
use App\Video\Moto\MotoDesignAssembly;

/**
 * A Phase 3 answer read and checked by the workflow of its manifest, the output a succeeded run stores for it, and
 * whether a stored design may be replaced. Reads only.
 */
final class DesignAnswer
{
    public function __construct(private readonly DesignApprovalLock $approval) {}

    /**
     * @param  array<string, mixed>  $run  the prepared run
     * @param  ?array<string, mixed>  $manifest  the bundle the stage was sent with
     * @return array{0: ?object, 1: array<string, mixed>}
     */
    public function evaluate(string $raw, array $run, ?array $manifest): array
    {
        $adapter = is_string($manifest['workflow'] ?? null) ? DesignService::adapter($manifest['workflow']) : $run['adapter'];

        return $adapter->evaluate($raw, [
            'prompt_version' => DesignService::instructionVersion($run['prompt']),
            'forbidden' => self::forbiddenWords((string) $run['prompt']->prompt_content),
            'model_sheet' => $run['model_sheet'] ?? DesignService::modelSheet($adapter->modelSheetConfig($manifest)),
        ] + $run, $manifest);
    }

    /**
     * @param  array<string, mixed>  $run  the prepared run
     * @return array<string, mixed> the output a run stores for the answer of the model: turned back from the entries the API held it to when the run names a converter, then joined into the whole record when the run assembles one
     *
     * @throws StageAnswerRejected when the run names a converter the code does not have or one without an assembly, or the answer cannot be turned back or joined
     */
    public function output(array $run, string $raw): array
    {
        $converter = $run['input']['output_converter'] ?? null;

        if (array_key_exists(MotoDesignAssembly::SOURCES_V4, (array) $run['input'])) {
            if ($converter !== null || is_array($run['assembly'] ?? null)) {
                throw new StageAnswerRejected('Lượt chạy '.MotoContract::DESIGN_FORMAT_V4.' khai converter hoặc assembly — bản v4 lưu nguyên câu trả lời đã kiểm, không đổi dạng.');
            }

            MotoDesignAssembly::decodeV4($raw, MotoDesign::rowsSources((array) $run['input']), MotoDesign::rowsSchemaVersion((array) $run['input']));

            return $this->recorded($run, $raw);
        }

        if (! is_array($run['assembly'] ?? null)) {
            if ($converter !== null) {
                throw new StageAnswerRejected("Lượt chạy khai converter {$converter} mà không có assembly — không đọc phản hồi.");
            }

            return $this->recorded($run, $raw);
        }

        $converted = match ($converter) {
            null => $raw,
            MotoDesignAssembly::API_CONVERTER => MotoDesignAssembly::fromApiEntries($raw),
            MotoDesignAssembly::API_COMPACT_CONVERTER => MotoDesignAssembly::fromApiCompact($raw),
            MotoDesignAssembly::API_ROWS_CONVERTER => MotoDesignAssembly::fromApiRows($raw),
            default => throw new StageAnswerRejected('Lượt chạy khai converter '.json_encode($converter, JSON_UNESCAPED_UNICODE).' mà code không có — không đọc phản hồi.'),
        };

        [$record, $found] = $run['adapter']->assemble($converted, $run['assembly']);
        $conversion = $converter === null ? [] : [
            'converter' => $converter,
            'converted_text' => $converted,
            'converted_sha256' => hash('sha256', $converted),
        ];

        return $this->recorded($run, $record) + [
            DesignService::ASSEMBLY_KEY => $found + ['provider_raw_text' => $raw, 'provider_sha256' => hash('sha256', $raw)] + $conversion + ['dna_stage_id' => $run['input']['dna_stage_id']],
            StageQueue::RECORD => $record,
        ];
    }

    /**
     * @param  array<string, mixed>  $run  a prepared run
     * @param  string  $raw  a design record: the whole record as it is stored, such as one revised by hand — never the answer of a model, so nothing is joined here
     * @param  ?VideoPlanningStage  $source  the design the record was made from; what its assembly found, with the answer its model gave, is kept with the new record as its origin
     * @return array<string, mixed> the output a succeeded design run stores for this record
     */
    public function outputFor(array $run, string $raw, ?VideoPlanningStage $source = null): array
    {
        $origin = is_array($source?->output_json) ? ($source->output_json[DesignService::ASSEMBLY_KEY] ?? null) : null;

        return $this->recorded($run, $raw) + (is_array($origin) ? [DesignService::ASSEMBLY_KEY => $origin + ['kept_from_stage_id' => (string) $source->id]] : []);
    }

    /** @param array<string, mixed> $run @return bool whether "Thiết kế lại" may replace the stored design: its rows no longer hold, or it fails RULE or keeps warnings */
    public function replaceable(VideoPlanningStage $served, array $run): bool
    {
        if ($this->approval->integrityProblem((string) $served->project_id, $served, (string) ($run['input']['workflow'] ?? '')) !== null) {
            return true;
        }

        $stored = is_array($served->input_json) && array_key_exists(MotoDesignAssembly::SOURCES_V4, $served->input_json) ? ['input' => $served->input_json] : [];
        $check = $this->evaluate((string) (is_array($served->output_json) ? ($served->output_json['raw_text'] ?? '') : ''), $stored + $run, self::manifestOf($served))[1];

        return ! MotoCheckRules::usable($check) || $check['warnings'] !== [];
    }

    /** @return ?array<string, mixed> the bundle a stored design was sent with */
    public static function manifestOf(VideoPlanningStage $stage): ?array
    {
        $manifest = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['manifest'] ?? null;

        return is_array($manifest) ? $manifest : null;
    }

    /**
     * @param  array<string, mixed>  $run  the prepared run
     * @param  string  $record  the whole design record: the answer of a model that writes it whole, a record joined from an answer, or a record revised by hand
     * @return array<string, mixed> the stored output of that record, checked as it is
     */
    private function recorded(array $run, string $record): array
    {
        [$filled, $check] = $this->evaluate($record, $run, $run['manifest']);
        [, $error] = JsonAnswer::parse($record);

        return [
            'execution' => (string) $run['input']['execution'],
            'prompt' => array_intersect_key($run['input'], array_flip(['category_id', 'workflow', 'phase_id', 'phase_revision', 'prompt_sha256'])),
            'dna_stage_id' => $run['input']['dna_stage_id'],
            'raw_text' => $record,
            'json_parse_error' => $error,
            'design' => $filled,
            'check' => $check,
        ];
    }

    /** @return list<string> */
    private static function forbiddenWords(string $prompt): array
    {
        if (preg_match('/\*\*Forbidden words\*\*[^:\n]*:\s*([^\n]+)/u', $prompt, $match) !== 1) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $word): string => trim($word, " .\t"),
            explode(',', $match[1]),
        )));
    }
}
