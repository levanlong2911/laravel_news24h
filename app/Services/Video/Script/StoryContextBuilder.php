<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Video\Llm\JsonAnswer;
use App\Video\Moto\MotoCheckRules;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/**
 * The story context both steps of a two-step Phase 4 send beside the film subject (policy script.story_context): copied
 * from the design the approved model sheet uses and from the DNA run that design was built from — the run its input names
 * in dna_stage_id, never the newest DNA of the project. Every value is copied as the answers wrote it; PHP reads ids and the
 * stored check, never the meaning. Reads only; no model is called.
 */
final class StoryContextBuilder
{
    public function __construct(private readonly VideoPlanningStageRepositoryInterface $stages) {}

    /**
     * @param  string  $projectId  the project the script is written for
     * @param  VideoPlanningStage  $design  the design run the approved model sheet uses, already read and matched to its pinned raw answer by the caller
     * @param  array<string, mixed>  $data  the data block of that design answer
     * @param  string  $version  the version of the story context the release declares
     * @return array{content: array{design_concept: string, dna_hero_moment: string, design_hero_moments: list<array<string, mixed>>}, source: array{dna_stage_id: string, dna_raw_sha256: string}, pin: array{version: string, sha256: string}} what the run sends under story_context: design_concept is data.motorcycle.concept, dna_hero_moment is /dna/hero_moment of the DNA the design names (an empty string when that DNA states none), design_hero_moments every entry of data.motorcycle.signature_moments whose hero is true, whole and in order; the DNA run and the sha256 of its raw answer, which the run pins as its source; the version and hash of the content
     *
     * @throws RuntimeException when the design names no DNA run, the run is not a succeeded DNA run of this project, it no longer passes its stored check or its answer holds no dna object: no other DNA is taken in its place and no model is called
     */
    public function build(string $projectId, VideoPlanningStage $design, array $data, string $version): array
    {
        $dnaStageId = is_array($design->input_json) ? ($design->input_json['dna_stage_id'] ?? null) : null;

        if (! is_string($dnaStageId) || $dnaStageId === '') {
            throw new RuntimeException('Bản thiết kế đang dùng không ghi lượt DNA nguồn (dna_stage_id) — không dựng được ngữ cảnh câu chuyện, không gọi model.');
        }

        $dna = $this->stages->findSucceededStageOfKind($projectId, $dnaStageId, PlanningStageName::DESIGN_DNA)
            ?? throw new RuntimeException('Lượt DNA nguồn của bản thiết kế đang dùng không còn, chưa chạy xong hoặc không thuộc dự án — không lấy DNA khác thay thế, không gọi model.');

        if (! MotoCheckRules::usable((array) ($dna->output_json['check'] ?? []))) {
            throw new RuntimeException('Lượt DNA nguồn của bản thiết kế đang dùng không còn đạt kiểm kỹ thuật đã lưu — không dựng ngữ cảnh câu chuyện từ nó, không gọi model.');
        }

        $answer = JsonAnswer::object((string) $dna->raw_response);
        $dnaBlock = is_array($answer['dna'] ?? null) ? $answer['dna'] : null;

        if ($dnaBlock === null) {
            throw new RuntimeException('Phản hồi gốc của lượt DNA nguồn không có object dna — không dựng ngữ cảnh câu chuyện, không gọi model.');
        }

        $motorcycle = is_array($data['motorcycle'] ?? null) ? $data['motorcycle'] : [];
        $content = [
            'design_concept' => is_string($motorcycle['concept'] ?? null) ? $motorcycle['concept'] : '',
            'dna_hero_moment' => is_string($dnaBlock['hero_moment'] ?? null) ? $dnaBlock['hero_moment'] : '',
            'design_hero_moments' => array_values(array_filter(
                (array) ($motorcycle['signature_moments'] ?? []),
                static fn (mixed $moment): bool => is_array($moment) && ($moment['hero'] ?? null) === true,
            )),
        ];

        return [
            'content' => $content,
            'source' => ['dna_stage_id' => (string) $dna->id, 'dna_raw_sha256' => hash('sha256', (string) $dna->raw_response)],
            'pin' => ['version' => $version, 'sha256' => CanonicalJson::hash($content)],
        ];
    }

    /**
     * @param  array<string, mixed>  $source  the source a script run pinned
     * @return ?string why the DNA run the story context was copied from is no longer the one the run pinned — gone, not a succeeded DNA run of the project, or its raw answer changed; null when it still is, or when the run pinned no story context
     */
    public function sourceProblem(string $projectId, array $source): ?string
    {
        if (! array_key_exists('dna_stage_id', $source)) {
            return null;
        }

        $dna = $this->stages->findSucceededStageOfKind($projectId, (string) $source['dna_stage_id'], PlanningStageName::DESIGN_DNA);

        if ($dna === null) {
            return 'Lượt DNA mà ngữ cảnh câu chuyện của kịch bản này sao chép từ đó không còn.';
        }

        return hash_equals((string) ($source['dna_raw_sha256'] ?? ''), hash('sha256', (string) $dna->raw_response))
            ? null
            : 'Lượt DNA mà ngữ cảnh câu chuyện của kịch bản này sao chép từ đó không còn nguyên vẹn.';
    }
}
