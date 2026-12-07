<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Models\VideoProject;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\StageQueue;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDesign;
use App\Video\Moto\MotoDesignAssembly;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Spec\ResolvedPhase;
use App\Video\Superyacht\Support\CanonicalJson;
use App\Video\YachtDesign\DesignWorkflow;
use RuntimeException;

/**
 * What one Phase 3 run is prepared from: the project, its passing DNA and the Phase 1 run that DNA ran on, the Phase 3
 * contract of the project, and the adapter of its workflow. Reads only; nothing is written and no model is called.
 */
final class DesignInputBuilder
{
    /** @var string the payload key that tells a moto-design-v4 run the ids it writes for: the features, departures, roles, views and coverage keys of its sources */
    public const DESIGN_KEYS = 'design_keys';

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
     * @return array{prompt: \App\Models\AiPhase, system: string, manifest: array<string, mixed>, payload: string, prompt_version: string, settings: array<string, mixed>, input: array<string, mixed>, metadata: array<string, mixed>, dna: array<mixed>, source_identity: array<mixed>, project_id: string, model_sheet?: array<string, mixed>, adapter?: DesignWorkflow, output_schema: ?string} the run of the project now, from its passing DNA and the Phase 3 contract it uses; output_schema is the JSON Schema the API holds the answer to, null when the run sends the prompt alone
     *
     * @throws RuntimeException when the DNA, the Phase 1 run, the contract, the prompt or the JSON Schema the release asks the API to hold cannot give a run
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
        $rowsDesign = MotoContract::is($workflow) && MotoDesign::format($manifest) === MotoContract::DESIGN_FORMAT_V4;
        $designSources = $rowsDesign ? MotoDesignAssembly::sourcesV4((string) $project->id, DesignService::instructionVersion($prompt), $dna, $modelSheet) : null;
        $assembly = $rowsDesign ? null : $adapter->assembly((string) $prompt->prompt_content, [
            'project_id' => (string) $project->id,
            'prompt_version' => DesignService::instructionVersion($prompt),
            'dna' => $dna,
            'model_sheet' => $modelSheet,
            'schemas' => $outputSchemas,
        ]);
        $payload = (string) json_encode(
            $adapter->payload((string) $project->id, DesignService::instructionVersion($prompt), $dna, $source, $dnaPanel, $modelSheet)
                + ($assembly === null ? [] : ['assembly' => $assembly['input']])
                + ($designSources === null ? [] : [self::DESIGN_KEYS => MotoDesignAssembly::inputV4($designSources)]),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $heading = (string) config('video.superyacht.design.schema_heading');
        $schemas = match (true) {
            $rowsDesign => [],
            $assembly !== null => ["## {$heading} — {$assembly['label']}\n\n```json\n{$assembly['schema']}\n```"],
            default => array_map(
                static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".$adapter->schemaText((string) $schema['content'])."\n```",
                $outputSchemas,
            ),
        };
        $settings = array_replace(DesignService::settings(), array_intersect_key($adapter->runSettings(), DesignService::settings()));
        $apiOutput = MotoContract::is($workflow) ? MotoPipelineRelease::structuredOutput($project, DesignService::ACTION, $bundle, (string) $settings['model']) : null;
        $outputSchema = null;
        $apiOutputInput = [];

        if ($rowsDesign) {
            $outputSchema = self::singleSchema($apiOutput, $outputSchemas, (int) $prompt->revision);
            $apiOutputInput = StageQueue::apiOutputInput($apiOutput, $outputSchema) + [
                MotoDesignAssembly::SOURCES_V4 => $designSources,
                MotoDesignAssembly::SOURCES_V4.'_sha256' => CanonicalJson::hash($designSources),
            ];
        } elseif ($apiOutput !== null) {
            if ($assembly === null) {
                throw new RuntimeException("Schema API {$apiOutput['label']} chỉ dùng với assembly protocol ".MotoDesignAssembly::PROTOCOL." mà prompt phase-3 revision {$prompt->revision} không khai — không gọi model.");
            }

            $outputSchema = MotoDesignAssembly::apiOutputSchema($apiOutput['content'], $assembly['sources']);
            $apiOutputInput = StageQueue::apiOutputInput($apiOutput, $outputSchema, MotoDesignAssembly::apiConverter($apiOutput['label']));
        }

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
            'output_schema' => $outputSchema,
            'input' => $apiOutputInput + ($assembly === null ? [] : [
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

    /**
     * @param  ?array{id: string, label: string, json_schema_id: string, sha256: string, content: string}  $apiOutput  the schema the phase links as api_output_template
     * @param  list<array{label: string, json_schema_id: string, sha256: string, content: string}>  $outputSchemas  the schemas the phase checks its answer against
     * @return string the schema a moto-design-v4 run sends in output_config.format: the one schema PHP checks the answer against, as it is pinned, never changed at run time
     *
     * @throws RuntimeException when the phase links no API schema, checks against more than one schema, or the schema it sends is not the schema it checks by label, hash and content: no model is called
     */
    private static function singleSchema(?array $apiOutput, array $outputSchemas, int $revision): string
    {
        if ($apiOutput === null) {
            throw new RuntimeException('Thiết kế '.MotoContract::DESIGN_FORMAT_V4." trả qua API theo JSON Schema MotoDesign 4.x mà prompt phase-3 revision {$revision} chưa liên kết schema đó làm ".ResolvedPhase::API_OUTPUT_SLOT.' — chạy php artisan db:seed --class=AiPhaseSeeder trước, không gọi model.');
        }

        $checked = $outputSchemas[0] ?? null;

        if (count($outputSchemas) !== 1 || $checked['label'] !== $apiOutput['label'] || ! hash_equals((string) $checked['sha256'], (string) $apiOutput['sha256']) || $checked['content'] !== $apiOutput['content']) {
            throw new RuntimeException("Schema gửi API {$apiOutput['label']} không phải đúng schema PHP kiểm (".implode(', ', array_column($outputSchemas, 'label')).') — bản '.MotoContract::DESIGN_FORMAT_V4.' dùng một schema duy nhất cho API và PHP, không gọi model.');
        }

        return $apiOutput['content'];
    }
}
