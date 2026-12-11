<?php

declare(strict_types=1);

namespace App\Services\Video\Inspiration;

use App\Models\AiPhase;
use App\Models\Article;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\StageQueue;
use App\Video\Article\RawArticle;
use App\Video\Concept\Orchestration\CanonicalConceptInputBuilder;
use App\Video\Inspiration\ClaudeInspirationAnalyst;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Superyacht\Spec\PhaseResolver;
use RuntimeException;

/**
 * Dựng đầu vào của một lượt Phase 1 (Inspiration): bài viết của dự án, prompt và JSON Schema của hợp đồng
 * spec.inspiration trong DB, thiết lập gọi model và manifest hợp đồng mà lượt ghim. Chỉ đọc — không gọi model,
 * không ghi dòng nào.
 */
final class InspirationInputBuilder
{
    /** @var list<string> the columns of the article the Phase 1 block is built from, the ones every stored run pinned the hash of: a project read with more columns builds the very same block */
    private const ARTICLE_COLUMNS = ['id', 'title', 'content', 'source_url', 'source_name'];

    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly CanonicalConceptInputBuilder $concept,
        private readonly PhaseResolver $resolver,
    ) {}

    /**
     * Lượt Phase 1 mà StageQueue gửi đi: đọc dự án, dựng nguồn và hợp đồng, kèm thiết lập gọi model.
     *
     * @return array{prompt: AiPhase, system: string, payload: string, prompt_version: string, settings: array<string, mixed>, input: array<string, mixed>, metadata: array<string, mixed>}
     *
     * @throws RuntimeException when the project, its article or its contract is not there: no model is called
     */
    public function build(string $projectId): array
    {
        // 1. The project, with the article the run reads.
        $project = $this->projects->getById($projectId) ?? throw new RuntimeException('Không tìm thấy dự án.');

        // 2-4. The article block and the contract of spec.inspiration the run pins, with the JSON Schema the API holds the answer to when the release asks for it.
        [$prompt, $articleBlock, $input, $system, $manifest, $outputSchema] = $this->request($project);

        // 5. What StageQueue sends and stores.
        return [
            'prompt' => $prompt,
            'system' => $system,
            'payload' => $articleBlock,
            'prompt_version' => ClaudeInspirationAnalyst::instructionVersion($prompt),
            'settings' => $this->concept->inspirationSettings() + ['timeout_seconds' => ClaudeInspirationAnalyst::TIMEOUT_SECONDS, 'attempts' => ClaudeInspirationAnalyst::MAX_ATTEMPTS],
            'input' => $input,
            'metadata' => ['manifest' => $manifest],
            'output_schema' => $outputSchema,
        ];
    }

    /**
     * Mot luot Phase 1 moi: system prompt va JSON Schema tu bundle DB cua spec.inspiration, ghim manifest.
     *
     * @param  ?string  $articleBlock  the article block a caller already built for this project, so it is not built again
     * @return array{0: AiPhase, 1: string, 2: array<string, mixed>, 3: string, 4: array<string, mixed>, 5: ?string} [$prompt, $articleBlock, $input, $system, $manifest, $outputSchema]: the last is the JSON Schema the API holds the answer to, null when the run sends the prompt alone; $system ends with the output schemas the record is checked against, or with that API schema itself when the run turns the answer into the record through a converter
     *
     * @throws RuntimeException when the contract, the prompt or the JSON Schema the release asks the API to hold is not there: no model is called
     */
    public function request(VideoProject $project, ?string $articleBlock = null): array
    {
        $category = $project->article?->category
            ?? throw new RuntimeException('The article of this project has no category.');
        $workflow = config('video.superyacht.contracts.categories')[$category->slug] ?? null;

        if (! is_string($workflow) || $workflow === '') {
            throw new RuntimeException("Category {$category->slug} has no configured workflow.");
        }

        // A run of a retired workflow is not prepared — neither for a request nor for a worker that took a queued one.
        RetiredWorkflow::refuse($project);

        $articleBlock ??=$this->article($project);
        $bundle = $this->resolver->forProject($project, ClaudeInspirationAnalyst::ACTION);

        $moto = MotoContract::is($workflow);

        if (! $bundle->ready()) {
            throw new RuntimeException('Hợp đồng '.ClaudeInspirationAnalyst::ACTION.' chưa sẵn sàng: '.implode('; ', $bundle->mismatches()).' — phát hành gói '.($moto ? 'moto-phase-1-inspiration-v1' : 'phase-1-inspiration-v3').' cho chủ đề này trước, không gọi model.');
        }

        $manifest = $bundle->manifest();
        $prompt = $bundle->phase();
        $markers = $moto
            ? [MotoContract::EVIDENCE_FORMAT, 'Input format: `'.MotoContract::ARTICLE_INPUT.'`']
            : [PhaseOneEvidence::FORMAT_V2, 'Input format: `'.PhaseOneEvidence::INPUT_FORMAT.'`'];

        foreach ($markers as $marker) {
            if (! str_contains((string) $prompt->prompt_content, $marker)) {
                throw new RuntimeException("Prompt phase-1 revision {$prompt->revision} không khai {$marker} mà code đang dùng — phát hành revision tương thích trước, không gọi model.");
            }
        }

        $apiOutput = $moto ? MotoPipelineRelease::structuredOutput($project, ClaudeInspirationAnalyst::ACTION, $bundle, (string) $this->concept->inspirationSettings()['model']) : null;
        $converter = $apiOutput === null ? null : MotoContract::evidenceApiConverter($apiOutput['label']);
        $apiOutputInput = $apiOutput === null ? [] : StageQueue::apiOutputInput($apiOutput, $apiOutput['content'], $converter);
        $shownSchemas = $converter === null ? $bundle->outputSchemas() : [$apiOutput];
        $schemas = array_map(
            static fn (array $schema): string => '## '.ClaudeInspirationAnalyst::SCHEMA_HEADING." — {$schema['label']}\n\n```json\n".trim($schema['content'])."\n```",
            $shownSchemas,
        );

        return [$prompt, $articleBlock, $apiOutputInput + [
            'execution' => $moto ? MotoContract::EVIDENCE_EXECUTION : ClaudeInspirationAnalyst::EXECUTION_V2,
            'article_id' => (string) $project->article->id,
            'category_id' => (string) $category->id,
            'workflow' => $workflow,
            'bundle_hash' => $bundle->bundleHash(),
            'phase_id' => (string) $prompt->id,
            'phase_revision' => (int) $prompt->revision,
            'prompt_sha256' => (string) $prompt->content_sha256,
            'article_sha256' => hash('sha256', $articleBlock),
        ] + $this->concept->inspirationSettings(), implode("\n\n", [...array_column($bundle->parts(), 'content'), ...$schemas]), $manifest, $apiOutput['content'] ?? null];
    }

    /** @return string the article of the project as the block the model reads */
    public function article(VideoProject $project): string
    {
        $article = $project->article ?? throw new RuntimeException('Dự án này không gắn với bài viết nào.');

        return $this->concept->articleBlock($this->rawArticle($article));
    }

    /** @throws RuntimeException when the article was read without a column the block is built from: no model is called */
    private function rawArticle(Article $article): RawArticle
    {
        $missing = array_diff(self::ARTICLE_COLUMNS, array_keys($article->getAttributes()));

        if ($missing !== []) {
            throw new RuntimeException('Bài viết của dự án được đọc thiếu cột '.implode(', ', $missing).' — không dựng được nguồn Phase 1, không gọi model.');
        }

        return new RawArticle(
            id: (string) $article->id,
            title: (string) $article->title,
            html: (string) $article->content,
            metadata: array_filter([
                'source_url' => $article->source_url,
                'source_name' => $article->source_name,
            ], static fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== ''),
        );
    }
}
