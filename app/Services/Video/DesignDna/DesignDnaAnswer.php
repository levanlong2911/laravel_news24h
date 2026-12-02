<?php

declare(strict_types=1);

namespace App\Services\Video\DesignDna;

use App\Models\VideoPlanningStage;
use App\Services\Video\PlanningStageStore;
use App\Video\DesignDna\DnaCheck;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDnaCheck;
use App\Video\Superyacht\Spec\PhaseResolver;
use RuntimeException;

/**
 * What a Phase 2 answer is: the output a run stores from it, and its check under the contract the run pinned. The
 * answer's own format never chooses the check. Reads only.
 */
final class DesignDnaAnswer
{
    public function __construct(
        private readonly PhaseResolver $resolver,
    ) {}

    /**
     * @param  array{input: array<string, mixed>, manifest: array<string, mixed>, schemas: list<array<string, string>>, inspiration: array<mixed>, flags: list<string>, brief: array<string, mixed>}  $run
     * @return array<string, mixed> what a claimed run stores from the model's answer
     */
    public function output(array $run, string $raw): array
    {
        $parsed = JsonAnswer::parse($raw);

        return [
            'execution' => (string) $run['input']['execution'],
            'prompt' => array_intersect_key($run['input'], array_flip(['category_id', 'workflow', 'phase_id', 'phase_revision', 'prompt_sha256', 'bundle_hash'])),
            'inspiration_stage_id' => $run['input']['inspiration_stage_id'],
            'flags' => $run['flags'],
            'raw_text' => $raw,
            'json_parse_error' => $parsed[1],
            'check' => $this->checkV2($parsed, $run, $run['manifest'], (string) $run['input']['execution']),
        ];
    }

    /**
     * @param  array{inspiration: array<mixed>, flags: list<string>, brief: array<string, mixed>, history: list<array<string, mixed>>}  $run
     * @param  ?array{0: mixed, 1: ?string}  $parsed  the answer of the stage as JsonAnswer::parse() already read it in this request
     * @return array<string, mixed> the check of the contract the stage pinned; the answer's own format never chooses it
     */
    public function checkOf(VideoPlanningStage $stage, array $run, ?array $parsed = null): array
    {
        $raw = (string) (is_array($stage->output_json) ? ($stage->output_json['raw_text'] ?? '') : '');
        $input = is_array($stage->input_json) ? $stage->input_json : [];
        $execution = (string) ($input['execution'] ?? '');
        $parsed ??= JsonAnswer::parse($raw);

        if (! in_array($execution, [DesignDnaService::EXECUTION_V2, MotoContract::DNA_EXECUTION], true)) {
            return DnaCheck::evaluate(JsonAnswer::objectOf($parsed), $run['inspiration'], $run['flags'], null, DnaCheck::FORMAT);
        }

        return $this->checkV2($parsed, $run, PlanningStageStore::metadataOf($input)['manifest'] ?? null, $execution);
    }

    /** @param array{inspiration: array<mixed>, flags: list<string>, brief: array<string, mixed>, history: list<array<string, mixed>>} $run @return bool whether the stored DNA failed its technical check, so "Tạo lại DNA" may replace it */
    public function replaceable(VideoPlanningStage $served, array $run): bool
    {
        return ! MotoCheckRules::usable($this->checkOf($served, $run));
    }

    /**
     * @param  array{0: mixed, 1: ?string}  $parsed  the answer as JsonAnswer::parse() read it
     * @return array{judge_score: mixed, closest_known: mixed} the novelty a yacht answer scored itself, which the yacht design reads from the panel
     */
    public static function ownNovelty(array $parsed): array
    {
        $novelty = JsonAnswer::objectOf($parsed)['novelty'] ?? [];

        return ['judge_score' => $novelty['judge_score'] ?? null, 'closest_known' => $novelty['closest_known'] ?? null];
    }

    /**
     * A fault of the check itself — a schema that cannot be read or compiled — leaves a moto answer unscored with that cause; it is never a verdict on the answer.
     *
     * @param  array{0: mixed, 1: ?string}  $parsed  the answer as JsonAnswer::parse() read it
     * @param  array{manifest: array<string, mixed>, schemas: list<array<string, string>>, inspiration: array<mixed>, flags: list<string>, brief: array<string, mixed>, history: list<array<string, mixed>>}  $run
     * @param  mixed  $manifest  the contract the run pinned; when it is the very contract $run was prepared under, the schemas already read for $run are used and the manifest is not replayed again
     * @param  string  $execution  the execution the run pinned; a moto run is checked as moto-dna-v1
     * @return array<string, mixed>
     */
    private function checkV2(array $parsed, array $run, mixed $manifest, string $execution): array
    {
        $moto = $execution === MotoContract::DNA_EXECUTION;
        $schemas = [];
        $fault = null;
        $answer = JsonAnswer::objectOf($parsed);

        try {
            [$decoded] = $parsed;
            $schemas = is_array($manifest) && $manifest == $run['manifest']
                ? $run['schemas']
                : $this->resolver
                    ->fromManifest(is_array($manifest) ? $manifest : throw new RuntimeException('lượt này không lưu manifest hợp đồng'))
                    ->outputSchemas();
            $errors = is_object($decoded) ? ($moto ? MotoContract::structureErrors($decoded, $schemas) : PhaseOneEvidence::schemaErrors($decoded, $schemas)) : ['phản hồi không phải một object JSON'];
        } catch (\Throwable $e) {
            $fault = $moto ? MotoContract::structureFault($e, $schemas) : null;
            $errors = ['không kiểm được JSON Schema đã ghim: '.$e->getMessage()];
        }

        if (! $moto) {
            return DnaCheck::evaluate($answer, $run['inspiration'], $run['flags'], $errors, DnaCheck::FORMAT_V2);
        }

        $format = MotoContract::generation(is_array($manifest) ? $manifest : [], 'MotoDna') >= 2 ? MotoContract::DNA_FORMAT_V2 : MotoContract::DNA_FORMAT;
        $check = $fault === null
            ? MotoCheckRules::apply(MotoDnaCheck::evaluate($answer, $run['inspiration'], $run['flags'], $run['brief'], $run['history'], $errors, $format))
            : ['error' => $fault, 'config_fault' => true] + MotoDnaCheck::evaluate(null, $run['inspiration'], $run['flags'], $run['brief'], $run['history'], [], $format);

        return $check + ['technical_schema' => MotoContract::TECHNICAL_SCHEMA_VERSION];
    }
}
