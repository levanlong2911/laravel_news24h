<?php

namespace App\Providers;

use App\Models\PromptFramework;
use App\Observers\PromptFrameworkObserver;
use App\Services\ImageProxyService;
use App\Services\Video\GeminiImageClient;
use App\Services\Video\OpenAiImageClient;
use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Media\GeminiVeoVideoClient;
use App\Video\Media\MediaModelRegistry;
use App\Video\Media\ClipConcatenator;
use App\Video\Media\FfmpegBinary;
use App\Video\Media\FfmpegRunner;
use App\Video\Media\MediaProbe;
use App\Video\Media\Mp4Probe;
use App\Video\Media\StreamCompatibility;
use App\Video\Media\VideoFrameCounter;
use App\Video\Prompt\AnthropicTextClient;
use App\Video\Prompt\OpenAiTextClient;
use App\Video\Prompt\GeometryPromptAuthor;
use App\Video\Prompt\TextCompletionClient;
use App\Video\Concept\Claude\AnthropicStructuredOutputClient;
use App\Video\Scene\ScenePlanAuthor;
use App\Video\Screenplay\ScreenplayAuthor;
use GuzzleHttp\Client;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ImageProxyService::class, fn () => new ImageProxyService(new Client));

        // A hand revision of a design reads the design runs through the service that makes them.
        $this->app->bind(\App\Services\Video\DesignRevisionRuns::class, \App\Services\Video\YachtDesignService::class);

        // A film request and an approval read the film plan through the service that compiles it.
        $this->app->bind(\App\Services\Video\MotoFilmPlans::class, \App\Services\Video\MotoFilmPlanService::class);

        $this->app->bind(\App\Video\Moto\MotionReferenceApprovals::class, \App\Services\Video\Video3DRenderService::class);

        $this->app->singleton(
            OpenAiImageClient::class,
            static fn (Application $app): OpenAiImageClient => new OpenAiImageClient(
                http: $app->make(HttpFactory::class),
                storage: $app->make(FilesystemFactory::class),
                apiKey: (string) config('canonical_concept.openai.api_key'),
                baseUrl: (string) config('canonical_concept.openai.base_url'),
                disk: (string) config('video.openai_image.disk'),
                memoryLimit: (string) config('video.openai_image.memory_limit'),
                timeoutSeconds: (int) config('video.openai_image.timeout'),
            ),
        );

        $this->app->singleton(
            GeminiImageClient::class,
            static fn (Application $app): GeminiImageClient => new GeminiImageClient(
                http: $app->make(HttpFactory::class),
                storage: $app->make(FilesystemFactory::class),
                registry: $app->make(MediaModelRegistry::class),
                apiKey: (string) config('video.gemini.api_key'),
                baseUrl: (string) config('video.gemini.base_url'),
                disk: (string) config('video.gemini.disk'),
                memoryLimit: (string) config('video.openai_image.memory_limit'),
                timeoutSeconds: (int) config('video.gemini.image_timeout'),
            ),
        );

        $this->app->singleton(
            Mp4Probe::class,
            static fn (): Mp4Probe => new Mp4Probe(
                binary: (string) config('video.veo.ffprobe_bin'),
                timeoutSeconds: (int) config('video.veo.ffprobe_timeout'),
            ),
        );

        $this->app->singleton(
            FfmpegBinary::class,
            static function (): FfmpegBinary {
                [$binary, $source] = FfmpegBinary::resolve(
                    config('video.veo.ffmpeg_bin'),
                    (string) config('video.veo.ffprobe_bin'),
                );

                return new FfmpegBinary($binary, $source, (int) config('video.veo.ffmpeg_timeout'));
            },
        );

        $this->app->bind(MediaProbe::class, Mp4Probe::class);

        $this->app->singleton(
            VideoFrameCounter::class,
            static fn (): VideoFrameCounter => new VideoFrameCounter(
                binary: (string) config('video.veo.ffprobe_bin'),
            ),
        );

        $this->app->singleton(
            ClipConcatenator::class,
            static fn (Application $app): ClipConcatenator => new ClipConcatenator(
                probe: $app->make(Mp4Probe::class),
                ffmpeg: $app->make(FfmpegBinary::class),
                compatibility: $app->make(StreamCompatibility::class),
                frames: $app->make(VideoFrameCounter::class),
                tempRoot: (string) config('video.veo.compose_tmp_dir'),
                durationToleranceMs: (int) config('video.veo.concat_duration_tolerance_ms'),
            ),
        );
        $this->app->bind(FfmpegRunner::class, FfmpegBinary::class);
        $this->app->bind(\App\Video\Media\FrameCounter::class, VideoFrameCounter::class);

        $this->app->singleton(
            \App\Video\Media\FfmpegCapabilities::class,
            static fn (Application $app) => new \App\Video\Media\FfmpegCapabilities($app->make(FfmpegRunner::class)),
        );

        $this->app->singleton(
            \App\Video\FinalComposition\CompositionPlanBuilder::class,
            static fn (Application $app) => new \App\Video\FinalComposition\CompositionPlanBuilder(
                probe: $app->make(MediaProbe::class),
            ),
        );

        $this->app->singleton(
            \App\Video\FinalComposition\CompositionOutputVerifier::class,
            static fn (Application $app) => new \App\Video\FinalComposition\CompositionOutputVerifier(
                probe: $app->make(MediaProbe::class),
                frames: $app->make(\App\Video\Media\FrameCounter::class),
                ffmpeg: $app->make(FfmpegRunner::class),
                audioToleranceSamples: (int) config('video.veo.compose_audio_tolerance_samples'),
                timingToleranceMs: (int) config('video.veo.compose_timing_tolerance_ms'),
            ),
        );

        $this->app->singleton(
            \App\Services\Video\FinalCompositionReconciler::class,
            static fn (Application $app) => new \App\Services\Video\FinalCompositionReconciler(
                verifier: $app->make(\App\Video\FinalComposition\CompositionOutputVerifier::class),
                composeRoot: (string) config('video.veo.compose_final_dir'),
                // Doi phuc hoi chay o CLI, khong bi `max_execution_time` chan nhu
                // request web — nhung van phai co han, vi no bam va giai ma file lon.
                budgetSeconds: (int) config('video.veo.compose_budget_seconds'),
            ),
        );

        $this->app->singleton(
            \App\Video\FinalComposition\CompositionExecutor::class,
            static fn (Application $app) => new \App\Video\FinalComposition\CompositionExecutor(
                ffmpeg: $app->make(FfmpegRunner::class),
                capabilities: $app->make(\App\Video\Media\FfmpegCapabilities::class),
                inputs: new \App\Video\FinalComposition\CompositionInputs(
                    inputRoot: (string) config('video.veo.compose_input_root'),
                    maxTotalBytes: (int) config('video.veo.compose_max_input_bytes'),
                ),
                builder: $app->make(\App\Video\FinalComposition\CompositionPlanBuilder::class),
                verifier: $app->make(\App\Video\FinalComposition\CompositionOutputVerifier::class),
                composeRoot: (string) config('video.veo.compose_final_dir'),
                // Chan duoi `max_execution_time`: PHP giet request truoc khi ngan
                // sach cua ta het thi ta khong bao gio kip ghi lai trang thai, va
                // hang `composing` se o lai mai mai. `0` la khong gioi han (CLI).
                budgetSeconds: (static function (): int {
                    $wanted = (int) config('video.veo.compose_budget_seconds');
                    $limit = (int) ini_get('max_execution_time');

                    return $limit > 0 ? min($wanted, max(1, $limit - 10)) : $wanted;
                })(),
            ),
        );

        $this->app->singleton(
            GeminiVeoVideoClient::class,
            static fn (Application $app): GeminiVeoVideoClient => new GeminiVeoVideoClient(
                http: $app->make(HttpFactory::class),
                storage: $app->make(FilesystemFactory::class),
                apiKey: (string) config('video.gemini.api_key'),
                baseUrl: (string) config('video.gemini.base_url'),
                disk: (string) config('video.veo.disk'),
                timeoutSeconds: (int) config('video.veo.timeout'),
                maxBytes: (int) config('video.veo.max_bytes'),
                downloadHosts: (array) config('video.veo.download_hosts'),
            ),
        );

        $this->app->singleton(
            GeminiOmniVideoClient::class,
            static fn (Application $app): GeminiOmniVideoClient => new GeminiOmniVideoClient(
                http: $app->make(HttpFactory::class),
                files: $app->make(GeminiVeoVideoClient::class),
                apiKey: (string) config('video.gemini.api_key'),
                baseUrl: (string) config('video.gemini.base_url'),
                timeoutSeconds: (int) config('video.omni.timeout'),
                pollTimeoutSeconds: (int) config('video.omni.poll_timeout'),
                downloadHosts: (array) config('video.veo.download_hosts'),
            ),
        );

        $this->app->singleton(
            TextCompletionClient::class,
            static function (Application $app): TextCompletionClient {
                $http = $app->make(HttpFactory::class);
                $timeout = (int) config('image_prompt.timeout_seconds');
                $retryTimes = (int) config('image_prompt.retry_times');
                $retrySleep = (int) config('image_prompt.retry_sleep_ms');

                if (config('canonical_concept.provider') === 'openai') {
                    return new OpenAiTextClient(
                        http: $http,
                        apiKey: (string) config('canonical_concept.openai.api_key'),
                        baseUrl: (string) config('canonical_concept.openai.base_url'),
                        reasoningEffort: (string) config('canonical_concept.openai.reasoning_effort'),
                        timeoutSeconds: $timeout,
                        retryTimes: $retryTimes,
                        retrySleepMs: $retrySleep,
                    );
                }

                return new AnthropicTextClient(
                    http: $http,
                    apiKey: (string) config('canonical_concept.anthropic.api_key'),
                    baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                    apiVersion: (string) config('canonical_concept.anthropic.api_version'),
                    timeoutSeconds: $timeout,
                    retryTimes: $retryTimes,
                    retrySleepMs: $retrySleep,
                );
            }
        );

        $this->app->bind(
            'video.scene_plan.client',
            static function (Application $app): TextCompletionClient {
                $shared = $app->make(TextCompletionClient::class);

                if (! $shared instanceof OpenAiTextClient) {
                    return $shared;
                }

                return new OpenAiTextClient(
                    http: $app->make(HttpFactory::class),
                    apiKey: (string) config('canonical_concept.openai.api_key'),
                    baseUrl: (string) config('canonical_concept.openai.base_url'),
                    reasoningEffort: (string) config('video.scene_plan.effort'),
                    timeoutSeconds: (int) config('video.scene_plan.client.timeout_seconds'),
                    retryTimes: (int) config('video.scene_plan.client.retry_times'),
                    retrySleepMs: 0,
                    stream: (bool) config('video.scene_plan.client.stream'),
                );
            }
        );

        $this->app->singleton(
            'video.screenplay.design_author',
            static function (Application $app): ScreenplayAuthor {
                return new ScreenplayAuthor(
                    client: new \App\Video\Concept\OpenAi\TextClientStructuredAdapter(
                        new \App\Video\Prompt\OpenAiTextClient(
                            http: $app->make(HttpFactory::class),
                            apiKey: (string) config('canonical_concept.openai.api_key'),
                            baseUrl: (string) config('canonical_concept.openai.base_url'),
                            reasoningEffort: (string) config('video.screenplay.design.effort'),
                            timeoutSeconds: (int) config('video.screenplay.design.timeout_seconds'),
                            retryTimes: (int) config('video.screenplay.design.retry_times'),
                            retrySleepMs: 0,
                            stream: (bool) config('video.screenplay.design.stream'),
                        ),
                    ),
                    promptDir: (string) config('video.screenplay.design.prompt_dir'),
                    schemaPath: (string) config('video.screenplay.design.schema_path'),
                    promptVersion: (string) config('video.screenplay.design.prompt_version'),
                    model: (string) config('video.screenplay.design.model'),
                    maxTokens: (int) config('video.screenplay.design.max_tokens'),
                    contractVersion: (string) config('video.screenplay.design.contract_version'),
                    exampleGuidance: [
                        'A WORKED EXAMPLE',
                        'Its subject is deliberately unlike yours. Copy the way the decisions',
                        'were made. Never copy its vessel, its arrangement or its sentences.',
                        'It shows how an abstract question from the inspiration becomes one',
                        'whole design described precisely enough to build and draw.',
                        'Its finish level follows its own subject. The finish level of your',
                        'design, inside and out, follows your profile.',
                    ],
                    sourceKey: 'inspiration',
                );
            }
        );

        $this->app->singleton(
            'video.screenplay.design_repair_author',
            static function (Application $app): ScreenplayAuthor {
                return new ScreenplayAuthor(
                    client: new \App\Video\Concept\OpenAi\TextClientStructuredAdapter(
                        new \App\Video\Prompt\OpenAiTextClient(
                            http: $app->make(HttpFactory::class),
                            apiKey: (string) config('canonical_concept.openai.api_key'),
                            baseUrl: (string) config('canonical_concept.openai.base_url'),
                            reasoningEffort: (string) config('video.screenplay.design.repair.effort'),
                            timeoutSeconds: (int) config('video.screenplay.design.repair.timeout_seconds'),
                            retryTimes: 1,
                            retrySleepMs: 0,
                            stream: (bool) config('video.screenplay.design.stream'),
                        ),
                    ),
                    promptDir: (string) config('video.screenplay.design.prompt_dir'),
                    schemaPath: (string) config('video.screenplay.design.schema_path'),
                    promptVersion: (string) config('video.screenplay.design.prompt_version'),
                    model: (string) config('video.screenplay.design.model'),
                    maxTokens: (int) config('video.screenplay.design.repair.max_tokens'),
                    contractVersion: (string) config('video.screenplay.design.contract_version'),
                );
            }
        );

        $this->app->singleton(
            'video.screenplay.story_author',
            static function (Application $app): ScreenplayAuthor {
                return new ScreenplayAuthor(
                    client: new AnthropicStructuredOutputClient(
                        http: $app->make(HttpFactory::class),
                        apiKey: (string) config('canonical_concept.anthropic.api_key'),
                        baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                        apiVersion: (string) config('canonical_concept.anthropic.api_version'),
                        timeoutSeconds: (int) config('video.screenplay.story.timeout_seconds'),
                        retryTimes: (int) config('video.screenplay.story.retry_times'),
                        retrySleepMs: 0,
                        stream: (bool) config('video.screenplay.story.stream'),
                        effort: config('video.screenplay.story.effort'),
                    ),
                    promptDir: (string) config('video.screenplay.story.prompt_dir'),
                    schemaPath: (string) config('video.screenplay.story.schema_path'),
                    promptVersion: (string) config('video.screenplay.story.prompt_version'),
                    model: (string) config('video.screenplay.story.model'),
                    maxTokens: (int) config('video.screenplay.story.max_tokens'),
                    contractVersion: (string) config('video.screenplay.story.contract_version'),
                    exampleGuidance: [
                        'A WORKED EXAMPLE',
                        'Its subject is deliberately unlike yours. Copy the way the decisions',
                        'were made. Never copy its story, its people or its sentences.',
                        'It shows how a fixed design is followed from the drawing to the life',
                        'on board without changing any part of it.',
                    ],
                    sourceKey: 'design',
                );
            }
        );

        foreach (['location_author' => 'locations'] as $key => $step) {
            $this->app->singleton(
                'video.screenplay.'.$key,
                static function (Application $app) use ($step): ScreenplayAuthor {
                    return new ScreenplayAuthor(
                        client: new \App\Video\Concept\OpenAi\TextClientStructuredAdapter(
                            new \App\Video\Prompt\OpenAiTextClient(
                                http: $app->make(HttpFactory::class),
                                apiKey: (string) config('canonical_concept.openai.api_key'),
                                baseUrl: (string) config('canonical_concept.openai.base_url'),
                                reasoningEffort: (string) config("video.screenplay.{$step}.effort"),
                                timeoutSeconds: (int) config("video.screenplay.{$step}.timeout_seconds"),
                                retryTimes: (int) config("video.screenplay.{$step}.retry_times"),
                                retrySleepMs: 0,
                                stream: (bool) config("video.screenplay.{$step}.stream"),
                            ),
                        ),
                        promptDir: (string) config("video.screenplay.{$step}.prompt_dir"),
                        schemaPath: (string) config("video.screenplay.{$step}.schema_path"),
                        promptVersion: (string) config("video.screenplay.{$step}.prompt_version"),
                        model: (string) config("video.screenplay.{$step}.model"),
                        maxTokens: (int) config("video.screenplay.{$step}.max_tokens"),
                        contractVersion: (string) config("video.screenplay.{$step}.contract_version"),
                        exampleGuidance: [
                            'A WORKED EXAMPLE',
                            'Its subject is deliberately unlike yours. Copy the way the decisions',
                            'were made. Never copy its story, its characters, its locations or its',
                            'sentences.',
                            'It shows how a selected foundation yields the '.strtok($step, '_').' its scenes will need.',
                        ],
                        sourceKey: 'foundation',
                    );
                },
            );
        }

        foreach (['scene_author' => 'scenes'] as $key => $step) {
            $this->app->singleton(
                'video.screenplay.'.$key,
                static function (Application $app) use ($step): ScreenplayAuthor {
                    return new ScreenplayAuthor(
                        client: new AnthropicStructuredOutputClient(
                            http: $app->make(HttpFactory::class),
                            apiKey: (string) config('canonical_concept.anthropic.api_key'),
                            baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                            apiVersion: (string) config('canonical_concept.anthropic.api_version'),
                            timeoutSeconds: (int) config("video.screenplay.{$step}.timeout_seconds"),
                            retryTimes: (int) config("video.screenplay.{$step}.retry_times"),
                            retrySleepMs: 0,
                            stream: (bool) config("video.screenplay.{$step}.stream"),
                            effort: config("video.screenplay.{$step}.effort"),
                        ),
                        promptDir: (string) config("video.screenplay.{$step}.prompt_dir"),
                        schemaPath: (string) config("video.screenplay.{$step}.schema_path"),
                        promptVersion: (string) config("video.screenplay.{$step}.prompt_version"),
                        model: (string) config("video.screenplay.{$step}.model"),
                        maxTokens: (int) config("video.screenplay.{$step}.max_tokens"),
                        contractVersion: (string) config("video.screenplay.{$step}.contract_version"),
                        exampleGuidance: [
                            'A WORKED EXAMPLE',
                            'Its subject is deliberately unlike yours. Copy the way the decisions',
                            'were made. Never copy its story, its characters, its locations or its',
                            'sentences.',
                            'It shows how a selected foundation becomes scenes without changing it,',
                            'how coverage is accounted for, and how build state is written.',
                            'Its scene count belongs to its own foundation and is not a target.',
                        ],
                        sourceKey: 'foundation',
                    );
                }
            );
        }

        $this->app->bind(
            'video.anchor_prompt.client',
            static function (Application $app): TextCompletionClient {
                $shared = $app->make(TextCompletionClient::class);

                if (! $shared instanceof OpenAiTextClient) {
                    return $shared;
                }

                return new OpenAiTextClient(
                    http: $app->make(HttpFactory::class),
                    apiKey: (string) config('canonical_concept.openai.api_key'),
                    baseUrl: (string) config('canonical_concept.openai.base_url'),
                    reasoningEffort: (string) config('image_prompt.anchor_author.reasoning_effort'),
                    timeoutSeconds: (int) config('image_prompt.timeout_seconds'),
                    retryTimes: (int) config('image_prompt.retry_times'),
                    retrySleepMs: (int) config('image_prompt.retry_sleep_ms'),
                );
            }
        );

        $this->app->singleton(
            GeometryPromptAuthor::class,
            static function (Application $app): GeometryPromptAuthor {
                return new GeometryPromptAuthor(
                    client: $app->make('video.anchor_prompt.client'),
                    promptPath: (string) config('image_prompt.prompt_path'),
                    promptVersion: (string) config('image_prompt.prompt_version'),
                    model: (string) config('image_prompt.anchor_author.model'),
                    maxTokens: (int) config('image_prompt.'.config('canonical_concept.provider').'.max_tokens'),
                );
            }
        );

        $this->app->bind(
            'video.reference_prompt.client',
            static fn (Application $app): OpenAiTextClient => new OpenAiTextClient(
                http: $app->make(HttpFactory::class),
                apiKey: (string) config('canonical_concept.openai.api_key'),
                baseUrl: (string) config('canonical_concept.openai.base_url'),
                reasoningEffort: (string) config('image_prompt.reference.reasoning_effort'),
                timeoutSeconds: (int) config('image_prompt.timeout_seconds'),
                retryTimes: (int) config('image_prompt.retry_times'),
                retrySleepMs: (int) config('image_prompt.retry_sleep_ms'),
            ),
        );

        $this->app->bind(
            'video.reference_plan.client',
            static fn (Application $app): AnthropicStructuredOutputClient => new AnthropicStructuredOutputClient(
                http: $app->make(HttpFactory::class),
                apiKey: (string) config('canonical_concept.anthropic.api_key'),
                baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                apiVersion: (string) config('canonical_concept.anthropic.api_version'),
                timeoutSeconds: (int) config('image_prompt.reference_plan.timeout_seconds'),
                retryTimes: 0,
                retrySleepMs: 0,
                stream: true,
                effort: config('image_prompt.reference_plan.effort'),
            ),
        );

        $this->app->singleton(
            'video.character_prompt_author',
            static function (Application $app): GeometryPromptAuthor {
                return new GeometryPromptAuthor(
                    client: $app->make('video.anchor_prompt.client'),
                    promptPath: (string) config('image_prompt.character_prompt_path'),
                    promptVersion: (string) config('image_prompt.character_prompt_version'),
                    model: (string) config('image_prompt.anchor_author.model'),
                    maxTokens: (int) config('image_prompt.'.config('canonical_concept.provider').'.max_tokens'),
                );
            }
        );

        $this->app->singleton(
            \App\Video\Prompt\AnchorDesignPrompt::class,
            static fn (): \App\Video\Prompt\AnchorDesignPrompt => new \App\Video\Prompt\AnchorDesignPrompt(
                templatePath: (string) config('image_prompt.design_anchor.prompt_path'),
                version: (string) config('image_prompt.design_anchor.prompt_version'),
                geometryTemplatePath: (string) config('image_prompt.design_anchor.geometry_template_path'),
                geometryVersion: (string) config('image_prompt.design_anchor.geometry_version'),
            ),
        );

        // QA prompt model sheet: luon di Anthropic (Sonnet 5.5), cau hinh rieng.
        $this->app->bind(
            'video.model_sheet_qa.client',
            static fn (Application $app): AnthropicStructuredOutputClient => new AnthropicStructuredOutputClient(
                http: $app->make(HttpFactory::class),
                apiKey: (string) config('canonical_concept.anthropic.api_key'),
                baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                apiVersion: (string) config('canonical_concept.anthropic.api_version'),
                timeoutSeconds: (int) config('video.superyacht.model_sheet.qa.timeout_seconds'),
                retryTimes: 0,
                retrySleepMs: 0,
                stream: (bool) config('video.superyacht.model_sheet.qa.stream'),
                effort: config('video.superyacht.model_sheet.qa.effort'),
                thinking: (array) (config('video.superyacht.model_sheet.qa.thinking') ?? config('video.claude_stream.thinking')),
                idleTimeoutSeconds: (int) (config('video.superyacht.model_sheet.qa.idle_timeout_seconds') ?? config('video.claude_stream.idle_timeout_seconds')),
                progressEverySeconds: (int) config('video.claude_stream.progress_every_seconds'),
            ),
        );

        $this->app->bind(
            'video.anchor_geometry.client',
            static fn (Application $app): AnthropicStructuredOutputClient => new AnthropicStructuredOutputClient(
                http: $app->make(HttpFactory::class),
                apiKey: (string) config('canonical_concept.anthropic.api_key'),
                baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                apiVersion: (string) config('canonical_concept.anthropic.api_version'),
                timeoutSeconds: (int) config('image_prompt.anchor_geometry.timeout_seconds'),
                retryTimes: 0,
                retrySleepMs: 0,
                stream: true,
                effort: config('image_prompt.anchor_geometry.effort'),
            ),
        );

        $this->app->singleton(
            \App\Services\Video\CharacterAnchorPromptService::class,
            static fn (Application $app): \App\Services\Video\CharacterAnchorPromptService => new \App\Services\Video\CharacterAnchorPromptService(
                $app->make(\App\Services\Video\PlanningStageStore::class),
                $app->make(GeometryPromptAuthor::class),
                $app->make('video.character_prompt_author'),
                $app->make(\App\Services\Video\ProductionSelectionService::class),
                $app->make(\App\Services\Video\ScreenplaySubjectService::class),
                $app->make(\App\Services\Video\VesselDesignService::class),
                $app->make(\App\Video\Prompt\AnchorDesignPrompt::class),
            ),
        );

        $this->app->singleton(
            ScenePlanAuthor::class,
            static function (Application $app): ScenePlanAuthor {
                return new ScenePlanAuthor(
                    client: $app->make('video.scene_plan.client'),
                    promptPath: (string) config('video.scene_plan.prompt_path'),
                    promptVersion: (string) config('video.scene_plan.prompt_version'),
                    model: (string) (config('video.scene_plan.model')
                        ?: config('canonical_concept.'.config('canonical_concept.provider').'.model')),
                    maxTokens: (int) config('video.scene_plan.max_tokens'),
                );
            }
        );

        // Spec superyacht v6.3: chi phan kiem tai lieu (8 schema, 22 rang buoc).
        $superyacht = static fn (): array => (array) config('video.superyacht');
        $this->app->singleton(\App\Video\Superyacht\Validation\SchemaValidator::class, static fn () => \App\Video\Superyacht\Validation\SchemaValidator::fromConfig($superyacht()));
        $this->app->singleton(\App\Video\Superyacht\Validation\StateGeometryCompiler::class, static fn () => \App\Video\Superyacht\Validation\StateGeometryCompiler::fromConfig($superyacht()));
        $this->app->singleton(\App\Video\Superyacht\Support\BuildStates::class, static fn () => \App\Video\Superyacht\Support\BuildStates::fromConfig($superyacht()));
        $this->app->singleton(\App\Video\Superyacht\Validation\DocumentValidator::class, static fn () => \App\Video\Superyacht\Validation\DocumentValidator::fromConfig($superyacht()));
        $this->app->bind(\App\Video\Superyacht\Spec\PhaseResolver::class, static fn (Application $app): \App\Video\Superyacht\Spec\PhaseResolver => new \App\Video\Superyacht\Spec\PhaseResolver(
            static fn (): array => (array) ($superyacht()['contracts'] ?? []),
            $app->make(\App\Repositories\Interfaces\AiPhaseRepositoryInterface::class),
            $app->make(\App\Repositories\Interfaces\AiJsonSchemaRepositoryInterface::class),
            $app->make(\App\Repositories\Interfaces\CategoryRepositoryInterface::class),
            $app->make(\App\Repositories\Interfaces\VideoProjectRepositoryInterface::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        PromptFramework::observe(PromptFrameworkObserver::class);

        if (app()->runningInConsole()) {
            return;
        }
    }
}
