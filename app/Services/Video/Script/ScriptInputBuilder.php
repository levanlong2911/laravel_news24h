<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Models\AiPhase;
use App\Models\VideoProject;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Admin\ClaudeWriterService;
use App\Video\Script\ProjectsScriptDocument;
use App\Video\Superyacht\Spec\PhaseResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

/**
 * What one Phase 4 run of a project is prepared from: its workflow and adapter, the Phase 4 contract it uses, its brief
 * and the sources the adapter reads (the approved design and model sheet). Reads only; no model is called.
 */
final class ScriptInputBuilder
{
    public function __construct(
        private readonly ScriptSourceService $sources,
        private readonly PhaseResolver $resolver,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /**
     * @return array{adapter: \App\Video\Script\ScriptWorkflow, phase: AiPhase, system: string, payload: string, prompt_version: string, settings: array<string, mixed>, input: array<string, mixed>, metadata: array<string, mixed>}
     *
     * @throws RuntimeException when the contract, the prompt, the model, the brief or a source cannot give a run
     */
    public function build(string $projectId): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $adapter = $flow['adapter'];
        $bundle = $this->resolver->forProject($projectId, $flow['action']);

        if (! $bundle->ready()) {
            throw new RuntimeException("Hợp đồng {$flow['action']} chưa sẵn sàng: ".implode('; ', $bundle->mismatches()).' — chạy video:phase-release cho chủ đề này trước.');
        }

        $manifest = $bundle->manifest();
        $phase = $this->phases->findPhaseOrFail($manifest['phase']['id']);

        if (! str_contains((string) $phase->prompt_content, $adapter->format())) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} chưa yêu cầu định dạng {$adapter->format()} — cần publish revision tương thích trước khi viết kịch bản.");
        }

        if (! ClaudeWriterService::supports($adapter->settings()['model'])) {
            throw new RuntimeException('Model viết kịch bản '.$adapter->settings()['model'].' không có trong ClaudeWriterService::MODEL_CATALOG.');
        }

        $settings = $adapter->settings();
        $project = $this->projects->findProjectWith($projectId, ScriptSourceService::WORKFLOW_RELATIONS)
            ?? throw (new ModelNotFoundException)->setModel(VideoProject::class, [$projectId]);
        $settings['brief'] = ScriptBrief::of($project, $settings);

        if ($settings['history_enabled']) {
            throw new RuntimeException('Lịch sử kênh đang bật nhưng dự án chưa có nguồn xác định kênh — giữ video.superyacht.script.history.enabled = false; không dùng cùng chủ đề thay cho cùng kênh.');
        }

        $history = [];
        $inputs = $adapter->inputs($project, $settings['brief'], $history, (string) $phase->prompt_content);
        $wordLimits = $bundle->wordLimits();

        if ($wordLimits !== []) {
            $inputs['payload']['variables'] = (array) ($inputs['payload']['variables'] ?? []) + ['word_limits' => $wordLimits];
            $inputs['context']['word_limits'] = $wordLimits;
        }

        $promptVersion = "{$flow['workflow']}/{$phase->phase_code}@rev{$phase->revision}";
        $payload = (string) json_encode(['project_id' => $projectId, 'prompt_version' => $promptVersion] + $inputs['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $context = ['project_id' => $projectId, 'prompt_version' => $promptVersion] + $inputs['context'];

        return [
            'adapter' => $adapter,
            'phase' => $phase,
            'system' => $adapter->systemText(array_column($bundle->parts(), 'content'), $bundle->outputSchemas()),
            'payload' => $payload,
            'prompt_version' => $promptVersion,
            'settings' => $settings,
            'input' => [
                'execution' => $settings['execution'],
                'workflow' => $flow['workflow'],
                'category_id' => $flow['category_id'],
                'bundle_hash' => $bundle->bundleHash(),
                'phase_id' => (string) $phase->id,
                'phase_revision' => (int) $phase->revision,
                'prompt_sha256' => (string) $phase->content_sha256,
                'source' => $inputs['source'],
                'payload_sha256' => hash('sha256', $payload),
                'model' => $settings['model'],
                'effort' => $settings['effort'],
                'max_tokens' => $settings['max_tokens'],
                'check_version' => $adapter->checkVersion(),
                'projection_version' => $adapter->projectionVersion(),
            // The validation policy the run pins names it too: a run checked by other rules is never served from the cache, and a queued run is refused when the policy moved.
            ] + ($adapter instanceof ProjectsScriptDocument ? $adapter->validationInput($context) : []),
            'metadata' => [
                'manifest' => $manifest,
                'source' => $inputs['source'],
                'context' => $context,
                'brief' => $settings['brief'],
                'history' => $history,
                'history_scope' => 'disabled',
                'payload' => $payload,
            ],
        ];
    }
}
