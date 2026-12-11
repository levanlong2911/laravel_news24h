<?php

declare(strict_types=1);

namespace App\Services\Video\DesignDna;

use App\Enums\PlanningStageName;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Inspiration\InspirationService;
use App\Services\Video\StageQueue;
use App\Video\DesignDna\DnaCheck;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDnaCheck;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Spec\ResolvedPhase;
use RuntimeException;

/**
 * Builds a Phase 2 run: the prompt, schemas and payload of the contract a project runs under, from its passed Phase 1
 * run, its release and, for moto, the concept history of other projects. Reads only; nothing here stores a run.
 */
final class DesignDnaInputBuilder
{
    /** @var int how many passed DNA runs of other projects one read of the concept history takes; it reads on, batch after batch, until it holds enough concepts or no run is left, so this bounds a read and never the history */
    private const HISTORY_BATCH = 200;

    /** @var string the index a read of the concept history is held to: with a row limit the database otherwise scans the whole table, every large column of every run included, which measured about eighty times slower */
    private const HISTORY_INDEX = 'video_planning_stages_project_revision_stage_unique';

    public function __construct(
        private readonly InspirationService $inspirations,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly PhaseResolver $resolver,
    ) {}

    /** @return VideoProject the project with its article and category, which a run is prepared from */
    public function project(string $projectId): VideoProject
    {
        $project = $this->projects->getById($projectId);

        return $project !== null && $project->article !== null ? $project : throw new RuntimeException('Không tìm thấy dự án hoặc dự án không gắn bài viết.');
    }

    /**
     * @return ?string the release a new Phase 2 run of the project is prepared under, read without storing it: the one a moto project pinned, else the one it would keep from its first run on; null for any other workflow. A project that pinned one costs no query
     *
     * @throws RuntimeException when the configured release of new projects is not declared
     */
    public function release(VideoProject $project): ?string
    {
        $workflow = config('video.superyacht.contracts.categories')[$project->article?->category?->slug ?? ''] ?? null;

        return MotoContract::is($workflow)
            ? MotoPipelineRelease::chosen($project, fn (): bool => $this->stages->existsStageOfKind((string) $project->id, PlanningStageName::DESIGN_DNA))
            : null;
    }

    /**
     * @param  string  $release  what release() gave for the project
     * @return VideoProject a copy of the project that reads as holding that release, for preparing a run only: every step of the preparation resolves its revisions under the release the claim will store. The copy is never saved; the claim writes the release from the project it reads under the lock
     */
    public static function under(VideoProject $project, string $release): VideoProject
    {
        $copy = clone $project;
        $copy->setAttribute('metadata_json', [...(array) $project->metadata_json, MotoPipelineRelease::KEY => $release]);

        return $copy;
    }

    /**
     * @param  ?list<string>  $queuedHistory  the concept history stages a queued run was sent with, so a concept passed by another project while it waited changes nothing
     * @param  ?array<string, mixed>  $inspiration  the Phase 1 panel when the caller already read it
     * @param  ?array<string, mixed>  $queuedManifest  the manifest a queued run was sent with, so the worker prepares it under that contract
     * @param  ?string  $release  the release a new run of a moto project was prepared under, as release() read it; it is returned with the run so the claim checks and stores that very one
     * @return array{prompt: AiPhase, system: string, manifest: array<string, mixed>, schemas: list<array<string, string>>, release: ?string, payload: string, prompt_version: string, settings: array<string, mixed>, input: array<string, mixed>, metadata: array<string, mixed>, inspiration: array<mixed>, flags: list<string>, brief: array<string, mixed>, output_schema: ?string} output_schema is the JSON Schema the API holds the answer to, null when the run sends the prompt alone
     *
     * @throws RuntimeException when Phase 1, the contract, the prompt or the JSON Schema the release asks the API to hold is not there: no model is called
     */
    public function build(VideoProject $project, ?array $queuedHistory = null, ?array $inspiration = null, ?array $queuedManifest = null, ?string $release = null): array
    {
        $phaseOne = $inspiration ?? $this->inspirations->panel((string) $project->id, $project);

        if (! $phaseOne['source_passed'] || ! is_string($phaseOne['stage_id'])) {
            throw new RuntimeException('Phase 1 chưa đạt đánh giá nguồn, hoặc lượt đã ghim không còn khớp bài viết và prompt mà nó đã dùng.');
        }

        $category = $project->article?->category ?? throw new RuntimeException('Bài viết của dự án không có chủ đề.');
        $workflow = config('video.superyacht.contracts.categories')[$category->slug] ?? null;

        if (! is_string($workflow) || $workflow === '') {
            throw new RuntimeException("Chủ đề {$category->slug} chưa cấu hình workflow.");
        }

        // A run of a retired workflow is not prepared — neither for a request nor for a worker that took a queued one.
        RetiredWorkflow::refuse($project);

        $moto = MotoContract::is($workflow);
        $stage = $this->stages->findStageOutputOrFail($phaseOne['stage_id']);
        $inspiration = PhaseOneEvidence::inspiration(JsonAnswer::object((string) ($stage->output_json['raw_text'] ?? '')));

        if (! is_array($inspiration) || array_is_list($inspiration)) {
            throw new RuntimeException('Không đọc được khối inspiration của lượt Phase 1 đã đạt.');
        }

        if ($moto && MotoDnaCheck::departureIds($inspiration) === []) {
            throw new RuntimeException('Kết quả Phase 1 không có mục signature, styling, chassis, powertrain, technology hay visual nào mang ID để departure — không gọi model.');
        }

        if (! $moto && DnaCheck::departureIds($inspiration) === []) {
            throw new RuntimeException('Kết quả Phase 1 không có mục exterior, interior, technology, visual hay signature nào mang ID để departure — không gọi model.');
        }

        $bundle = $this->contract($project, $queuedManifest);

        if (! $bundle->ready()) {
            throw new RuntimeException('Hợp đồng '.DesignDnaService::ACTION.' chưa sẵn sàng: '.implode('; ', $bundle->mismatches()).' — dữ liệu phát hành Phase 2 của chủ đề này còn thiếu (prompt và hash vẫn khớp, chỉ thiếu schema hoặc liên kết schema): '.($moto ? 'chạy php artisan db:seed --class=AiPhaseSeeder' : 'phát hành gói phase-2-design-dna-v4').' trước, không gọi model.');
        }

        $manifest = $bundle->manifest();
        $prompt = $bundle->phase();
        $themed = $moto && MotoContract::generation($manifest, 'MotoDna') >= 2;
        $themedInput = self::themedInputFormat((string) $prompt->prompt_content);
        $detailedHistory = $themed && $themedInput === MotoContract::DNA_INPUT_V3;
        $markers = match (true) {
            $themed => [MotoContract::DNA_FORMAT_V2, 'Input format: `'.$themedInput.'`'],
            $moto => [MotoContract::DNA_FORMAT, 'Input format: `'.MotoContract::DNA_INPUT.'`'],
            default => [DnaCheck::FORMAT_V2, 'Input format: `'.DnaCheck::INPUT_FORMAT.'`'],
        };

        foreach ($markers as $marker) {
            if (! str_contains((string) $prompt->prompt_content, $marker)) {
                throw new RuntimeException("Prompt phase-2 revision {$prompt->revision} không khai {$marker} mà code đang dùng — phát hành revision tương thích trước, không gọi model.");
            }
        }

        $outputSchemas = $bundle->outputSchemas();
        $schemas = array_map(
            static fn (array $schema): string => '## '.DesignDnaService::SCHEMA_HEADING." — {$schema['label']}\n\n```json\n".trim($schema['content'])."\n```",
            $outputSchemas,
        );
        $flags = array_values(array_filter((array) ($phaseOne['source_check']['flags'] ?? []), 'is_string'));
        $brief = $moto ? self::motoBrief($themed ? $project : null) : [];
        [$history, $historyStages] = $moto
            ? $this->conceptHistory($project, ['phase_id' => (string) $prompt->id, 'bundle_hash' => $bundle->bundleHash(), 'inspiration_stage_id' => (string) $stage->id], $queuedHistory, $detailedHistory)
            : [[], []];
        $payload = (string) json_encode(
            $moto
                ? ['inspiration' => $inspiration, 'flags' => $flags, 'brief' => $brief, 'concept_history' => $history]
                : ['inspiration' => $inspiration, 'flags' => $flags],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $apiOutput = $moto ? MotoPipelineRelease::structuredOutput($project, DesignDnaService::ACTION, $bundle, (string) DesignDnaService::settings()['model']) : null;
        $apiOutputInput = $apiOutput === null ? [] : StageQueue::apiOutputInput($apiOutput, $apiOutput['content']);

        return [
            'prompt' => $prompt,
            'system' => implode("\n\n", [...array_column($bundle->parts(), 'content'), ...$schemas]),
            'manifest' => $manifest,
            'schemas' => $outputSchemas,
            'release' => $release,
            'payload' => $payload,
            'prompt_version' => DesignDnaService::instructionVersion($prompt),
            'settings' => DesignDnaService::settings(),
            'metadata' => ['manifest' => $manifest],
            'inspiration' => $inspiration,
            'flags' => $flags,
            'brief' => $brief,
            'history' => $history,
            'output_schema' => $apiOutput['content'] ?? null,
            'input' => $apiOutputInput + [
                'execution' => $moto ? MotoContract::DNA_EXECUTION : DesignDnaService::EXECUTION_V2,
                'article_id' => (string) $project->article->id,
                'category_id' => (string) $category->id,
                'workflow' => $workflow,
                'bundle_hash' => $bundle->bundleHash(),
                'phase_id' => (string) $prompt->id,
                'phase_revision' => (int) $prompt->revision,
                'prompt_sha256' => (string) $prompt->content_sha256,
                'inspiration_stage_id' => (string) $stage->id,
                'payload_sha256' => hash('sha256', $payload),
            ] + ($moto ? ['concept_history_stage_ids' => $historyStages] : []) + DesignDnaService::settings(),
        ];
    }

    /**
     * @param  ?array<string, mixed>  $queued  the manifest a queued run was sent with, so a worker prepares it under the contract it was queued with
     * @return ResolvedPhase the Phase 2 contract a run is prepared under: for a worker, the one the queued run was sent with, whatever the project pinned since; otherwise the one the project pinned, else the one its release lists now
     *
     * @throws RuntimeException when a pinned or queued contract can no longer be replayed; the project is never moved to another revision by itself
     */
    private function contract(VideoProject $project, ?array $queued = null): ResolvedPhase
    {
        $pinned = $project->metadata_json[DesignDnaService::CONTRACT_KEY]['manifest'] ?? null;
        $manifest = $queued ?? (is_array($pinned) ? $pinned : null);

        if (! is_array($manifest)) {
            return $this->resolver->forProject($project, DesignDnaService::ACTION);
        }

        try {
            return $this->resolver->fromManifest($manifest);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Hợp đồng Phase 2 '.($queued !== null ? 'của lượt đã xếp hàng' : 'đã ghim của dự án').' không còn dựng lại được: '.$e->getMessage().' — không tự chuyển sang revision khác, không gọi model.', 0, $e);
        }
    }

    /**
     * @param  string  $promptContent  the prompt of the Phase 2 revision the release pinned
     * @return string the input format of a themed (MotoDna 2) run that prompt reads: moto-dna-input-v3, whose concept history also carries colour direction, motif placement and emotion, when the prompt declares it, otherwise moto-dna-input-v2
     */
    public static function themedInputFormat(string $promptContent): string
    {
        return str_contains($promptContent, 'Input format: `'.MotoContract::DNA_INPUT_V3.'`') ? MotoContract::DNA_INPUT_V3 : MotoContract::DNA_INPUT_V2;
    }

    /**
     * @param  ?VideoProject  $themed  the project of a run under the cinematic release, null for a run under the earlier contract
     * @return array<string, mixed> the brief config fixes for a moto build; under the cinematic release also brief.direction with every field null, as its prompt reads it, so the model decides the whole direction itself
     */
    private static function motoBrief(?VideoProject $themed = null): array
    {
        $config = (array) config('video.moto.brief');
        $brief = [];

        foreach (['platform', 'keep', 'change_scope', 'rider', 'purpose', 'limits'] as $key) {
            $brief[$key] = $config[$key] ?? null;
        }

        return $themed === null ? $brief : $brief + ['direction' => array_fill_keys(MotoPipelineRelease::DIRECTION_FIELDS, null)];
    }

    /**
     * @param  array{phase_id: string, bundle_hash: string, inspiration_stage_id: string}  $contract  what this DNA run is pinned to
     * @param  ?list<string>  $queued  the history stages a queued run was sent with; they win over every other source
     * @param  bool  $detailed  whether the prompt reads moto-dna-input-v3: each concept then also carries the color_direction, the motif placement (motif_placement) and the emotion of its DNA
     * @return array{0: list<array{id: string, theme: string, silhouette: string, features: list<string>, motifs: list<string>, color_direction?: string, motif_placement?: string, emotion?: string}>, 1: list<string>} the passed moto concepts of other projects with the DNA stages they come from: the snapshot a queued run or a passed run of this project and contract was sent with, in its stored order, or, while there is none, the newest concept of every other project passed before now, newest first, up to the configured number. Those are read HISTORY_BATCH runs at a time, newest finished first and by id among runs finished together, with only the columns the history is built from; a project already in the history is left out of the next read, so many runs of one project never hide the others
     */
    private function conceptHistory(VideoProject $project, array $contract, ?array $queued = null, bool $detailed = false): array
    {
        $pinned = $queued ?? ($this->stages->findFirstPassedDnaRunFor((string) $project->id, MotoContract::DNA_EXECUTION, $contract['phase_id'], $contract['bundle_hash'], $contract['inspiration_stage_id'])
            ?->input_json['concept_history_stage_ids'] ?? null);
        $limit = (int) config('video.moto.concept_history_limit');
        $history = [];
        $sources = [];
        $take = static function (VideoPlanningStage $stage, mixed $output) use (&$history, &$sources, $limit, $detailed): bool {
            $dna = JsonAnswer::object((string) (is_array($output) ? ($output['raw_text'] ?? '') : ''))['dna'] ?? null;

            if (isset($history[$stage->project_id]) || ! is_array($dna)) {
                return false;
            }

            $concept = [
                'id' => sprintf('H%02d', count($history) + 1),
                'theme' => (string) $dna['theme'],
                'silhouette' => (string) $dna['silhouette'],
                'features' => array_map(static fn (array $feature): string => "{$feature['name']}: {$feature['what']}", (array) $dna['features']),
                'motifs' => array_values(array_column((array) $dna['departures'], 'result')),
            ];

            if ($detailed) {
                $visualIdentity = is_array($dna['visual_identity'] ?? null) ? $dna['visual_identity'] : [];
                $concept['color_direction'] = (string) ($visualIdentity['color_direction'] ?? '');
                $concept['motif_placement'] = (string) ($visualIdentity['motif'] ?? '');
                $concept['emotion'] = (string) ($dna['emotion'] ?? '');
            }

            $history[$stage->project_id] = $concept;
            $sources[] = (string) $stage->id;

            return count($history) >= $limit;
        };

        if (is_array($pinned)) {
            $stages = $this->stages->findStagesByIdsWithColumns($pinned, ['id', 'project_id', 'output_json'])
                ->sortBy(static fn (VideoPlanningStage $stage): int => (int) array_search((string) $stage->id, $pinned, true));

            foreach ($stages as $stage) {
                if ($take($stage, $stage->output_json)) {
                    break;
                }
            }

            return [array_values($history), $sources];
        }

        $after = null;

        do {
            $batch = $this->stages->findPassedDnaBatch(MotoContract::DNA_EXECUTION, self::HISTORY_INDEX, (string) $project->id, array_keys($history), $after, self::HISTORY_BATCH)
                ->values();
            $outputs = [];

            foreach ($batch as $position => $stage) {
                if (isset($history[$stage->project_id])) {
                    continue;
                }

                if (! array_key_exists((string) $stage->id, $outputs)) {
                    $next = $batch->slice($position)
                        ->reject(static fn (VideoPlanningStage $row): bool => isset($history[$row->project_id]) || array_key_exists((string) $row->id, $outputs))
                        ->unique('project_id')
                        ->pluck('id');

                    foreach ($this->stages->findStagesByIdsWithColumns($next, ['id', 'output_json']) as $row) {
                        $outputs[(string) $row->id] = $row->output_json;
                    }
                }

                if ($take($stage, $outputs[(string) $stage->id] ?? null)) {
                    break 2;
                }
            }

            $last = $batch->last();
            $after = $last === null ? null : [$last->getRawOriginal('finished_at'), (string) $last->id];
        } while ($batch->count() === self::HISTORY_BATCH);

        return [array_values($history), $sources];
    }
}
