<?php

declare(strict_types=1);

namespace App\Services\Video\Inspiration;

use App\Models\AiPhase;
use App\Models\Article;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Video\Article\RawArticle;
use App\Video\Concept\Orchestration\CanonicalConceptInputBuilder;
use App\Video\Inspiration\ClaudeInspirationAnalyst;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Moto\MotoContract;
use App\Video\Superyacht\Spec\PhaseResolver;
use RuntimeException;

/**
 * Dựng đầu vào của một lượt Phase 1 (Inspiration): bài viết của dự án, prompt và JSON Schema của hợp đồng
 * spec.inspiration trong DB, thiết lập gọi model và manifest hợp đồng mà lượt ghim. Chỉ đọc — không gọi model,
 * không ghi dòng nào.
 */
final class InspirationInputBuilder
{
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

        // 2-4. The article block and the contract of spec.inspiration the run pins.
        [$prompt, $articleBlock, $input, $system, $manifest] = $this->request($project);

        // 5. What StageQueue sends and stores.
        return [
            'prompt' => $prompt,
            'system' => $system,
            'payload' => $articleBlock,
            'prompt_version' => ClaudeInspirationAnalyst::instructionVersion($prompt),
            'settings' => $this->concept->inspirationSettings() + ['timeout_seconds' => ClaudeInspirationAnalyst::TIMEOUT_SECONDS, 'attempts' => ClaudeInspirationAnalyst::MAX_ATTEMPTS],
            'input' => $input,
            'metadata' => ['manifest' => $manifest],
        ];
    }

    /**
     * Mot luot Phase 1 moi: system prompt va JSON Schema tu bundle DB cua spec.inspiration, ghim manifest.
     *
     * @param  ?string  $articleBlock  the article block a caller already built for this project, so it is not built again
     * @return array{0: AiPhase, 1: string, 2: array<string, mixed>, 3: string, 4: array<string, mixed>} [$prompt, $articleBlock, $input, $system, $manifest]
     */
    public function request(VideoProject $project, ?string $articleBlock = null): array
    {
        $category = $project->article?->category
            ?? throw new RuntimeException('The article of this project has no category.');
        $workflow = config('video.superyacht.contracts.categories')[$category->slug] ?? null;

        if (! is_string($workflow) || $workflow === '') {
            throw new RuntimeException("Category {$category->slug} has no configured workflow.");
        }

        $articleBlock ??= $this->article($project);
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

        $schemas = array_map(
            static fn (array $schema): string => '## '.ClaudeInspirationAnalyst::SCHEMA_HEADING." — {$schema['label']}\n\n```json\n".trim($schema['content'])."\n```",
            $bundle->outputSchemas(),
        );

        return [$prompt, $articleBlock, [
            'execution' => $moto ? MotoContract::EVIDENCE_EXECUTION : ClaudeInspirationAnalyst::EXECUTION_V2,
            'article_id' => (string) $project->article->id,
            'category_id' => (string) $category->id,
            'workflow' => $workflow,
            'bundle_hash' => $bundle->bundleHash(),
            'phase_id' => (string) $prompt->id,
            'phase_revision' => (int) $prompt->revision,
            'prompt_sha256' => (string) $prompt->content_sha256,
            'article_sha256' => hash('sha256', $articleBlock),
        ] + $this->concept->inspirationSettings(), implode("\n\n", [...array_column($bundle->parts(), 'content'), ...$schemas]), $manifest];
    }

    /** @return string the article of the project as the block the model reads */
    public function article(VideoProject $project): string
    {
        $article = $project->article ?? throw new RuntimeException('Dự án này không gắn với bài viết nào.');

        return $this->concept->articleBlock($this->rawArticle($article));
    }

    private function rawArticle(Article $article): RawArticle
    {
        return new RawArticle(
            id: (string) $article->id,
            title: (string) $article->title,
            html: (string) $article->content,
            metadata: array_filter([
                'source_url' => $article->source_url,
                'source_title' => $article->source_title,
                'source_name' => $article->source_name,
                'published_at' => $article->published_at?->toIso8601String(),
            ], static fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== ''),
        );
    }
}
