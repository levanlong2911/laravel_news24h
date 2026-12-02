<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Models\VideoProject;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\YachtDesign\DesignWorkflow;
use RuntimeException;

/**
 * What one Phase 3 run is prepared from: the project, its passing DNA and the Phase 1 run that DNA ran on, the Phase 3
 * contract of the project, and the adapter of its workflow. Reads only; nothing is written and no model is called.
 */
final class DesignInputBuilder
{
    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly DesignDnaService $dna,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PhaseResolver $resolver,
        private readonly AiPhaseRepositoryInterface $phases,
    ) {}

    /** @throws RuntimeException when the project is not there or has no article */
    public function project(string $projectId): VideoProject
    {
        $project = $this->projects->getById($projectId);

        return $project !== null && $project->article !== null ? $project : throw new RuntimeException('Không tìm thấy dự án hoặc dự án không gắn bài viết.');
    }

    public static function workflowOf(?VideoProject $project): string
    {
        return (string) (config('video.superyacht.contracts.categories')[$project?->article?->category?->slug ?? ''] ?? '');
    }

    /**
     * @param  ?array<string, mixed>  $dnaPanel  the DNA panel the page already built, so it is not built again
     * @return array{prompt: \App\Models\AiPhase, system: string, manifest: array<string, mixed>, payload: string, prompt_version: string, settings: array<string, mixed>, input: array<string, mixed>, metadata: array<string, mixed>, dna: array<mixed>, source_identity: array<mixed>, project_id: string, model_sheet?: array<string, mixed>, adapter?: DesignWorkflow} the run of the project now, from its passing DNA and the Phase 3 contract it uses
     *
     * @throws RuntimeException when the DNA, the Phase 1 run, the contract or the prompt cannot give a run
     */
    public function build(VideoProject $project, ?array $dnaPanel = null): array
    {
        $dnaPanel ??= $this->dna->panel((string) $project->id);

        if (! $dnaPanel['phase3_ready'] || ! is_string($dnaPanel['stage_id'])) {
            throw new RuntimeException('Design DNA chưa đạt kiểm kỹ thuật cho đúng Phase 1 và prompt hiện tại.');
        }

        $dnaStage = $this->stages->findStageWithSnapshotOrFail($dnaPanel['stage_id']);
        $dna = JsonAnswer::object((string) ($dnaStage->output_json['raw_text'] ?? ''))['dna'] ?? null;
        // A DNA that is phase3_ready ran on the current Phase 1 run: its input names that run, and it was read just now.
        $phaseOne = $this->stages->findStageWithSnapshot($dnaStage->input_json['inspiration_stage_id'] ?? null);
        $source = PhaseOneEvidence::inspiration(JsonAnswer::object((string) ($phaseOne?->output_json['raw_text'] ?? '')));
        $identity = $source['source_identity'] ?? null;

        if (! is_array($dna) || ! is_array($identity)) {
            throw new RuntimeException('Không đọc được dna hoặc source_identity đã đạt.');
        }

        $category = $project->article?->category ?? throw new RuntimeException('Bài viết của dự án không có chủ đề.');
        $workflow = (string) (config('video.superyacht.contracts.categories')[$category->slug] ?? '');
        $adapter = DesignService::adapter($workflow);
        $bundle = $this->resolver->forProject((string) $project->id, DesignService::ACTION);

        if (! $bundle->ready()) {
            throw new RuntimeException('Hợp đồng '.DesignService::ACTION.' chưa sẵn sàng: '.implode('; ', $bundle->mismatches()).'.');
        }

        $manifest = $bundle->manifest();
        $prompt = $this->phases->findPhaseOrFail($manifest['phase']['id']);

        foreach ($adapter->markers($manifest) as $marker) {
            if (! str_contains((string) $prompt->prompt_content, $marker)) {
                throw new RuntimeException("Prompt phase-3 revision {$prompt->revision} không khai {$marker} mà code đang dùng — phát hành revision tương thích trước khi thiết kế, không gọi model.");
            }
        }

        $modelSheet = DesignService::modelSheet($adapter->modelSheetConfig($manifest));
        $outputSchemas = $bundle->outputSchemas();
        $assembly = $adapter->assembly((string) $prompt->prompt_content, [
            'project_id' => (string) $project->id,
            'prompt_version' => DesignService::instructionVersion($prompt),
            'dna' => $dna,
            'model_sheet' => $modelSheet,
            'schemas' => $outputSchemas,
        ]);
        $payload = (string) json_encode(
            $adapter->payload((string) $project->id, DesignService::instructionVersion($prompt), $dna, $source, $dnaPanel, $modelSheet) + ($assembly === null ? [] : ['assembly' => $assembly['input']]),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $heading = (string) config('video.superyacht.design.schema_heading');
        $schemas = $assembly !== null
            ? ["## {$heading} — {$assembly['label']}\n\n```json\n{$assembly['schema']}\n```"]
            : array_map(
                static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".$adapter->schemaText((string) $schema['content'])."\n```",
                $outputSchemas,
            );
        $settings = array_replace(DesignService::settings(), array_intersect_key($adapter->runSettings(), DesignService::settings()));

        return [
            'prompt' => $prompt,
            'system' => implode("\n\n", [...array_column($bundle->parts(), 'content'), ...$schemas]),
            'manifest' => $manifest,
            'payload' => $payload,
            'prompt_version' => DesignService::instructionVersion($prompt),
            'settings' => $settings,
            'metadata' => ['manifest' => $manifest],
            'dna' => $dna,
            'source_identity' => $identity,
            'project_id' => (string) $project->id,
            'model_sheet' => $modelSheet,
            'adapter' => $adapter,
            'assembly' => $assembly,
            'input' => ($assembly === null ? [] : [
                'assembly_protocol' => $assembly['protocol'],
                'assembly_sources_sha256' => $assembly['sources_sha256'],
                'assembly_dna_sha256' => $assembly['dna_sha256'],
                'generation_schema_sha256' => $assembly['schema_sha256'],
                'final_schema_sha256' => $assembly['final_schema_sha256'],
            ]) + [
                'execution' => $adapter->execution(),
                'article_id' => (string) $project->article->id,
                'category_id' => (string) $category->id,
                'workflow' => $workflow,
                'bundle_hash' => $bundle->bundleHash(),
                'phase_id' => (string) $prompt->id,
                'phase_revision' => (int) $prompt->revision,
                'prompt_sha256' => (string) $prompt->content_sha256,
                'dna_stage_id' => (string) $dnaStage->id,
                'payload_sha256' => hash('sha256', $payload),
            ] + ($adapter->checkVersion() === null ? [] : ['check_version' => $adapter->checkVersion()]) + $settings,
        ];
    }
}
