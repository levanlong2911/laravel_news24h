<?php

namespace App\Providers;

use App\Models\PromptFramework;
use App\Observers\PromptFrameworkObserver;
use App\Services\ImageProxyService;
use App\Services\Video\GeminiImageClient;
use App\Services\Video\OpenAiImageClient;
use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Media\GeminiVeoVideoClient;
use App\Video\Media\SandMagiVideoClient;
use App\Video\Media\MediaModelRegistry;
use App\Video\Media\ClipConcatenator;
use App\Video\Media\FfmpegBinary;
use App\Video\Media\FfmpegRunner;
use App\Video\Media\MediaProbe;
use App\Video\Media\Mp4Probe;
use App\Video\Media\StreamCompatibility;
use App\Video\Media\VideoFrameCounter;
use App\Video\Concept\Claude\AnthropicStructuredOutputClient;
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
        $this->app->bind(\App\Services\Video\DesignRevisionRuns::class, \App\Services\Video\Design\DesignService::class);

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
            SandMagiVideoClient::class,
            static fn (Application $app): SandMagiVideoClient => new SandMagiVideoClient(
                http: $app->make(HttpFactory::class),
                storage: $app->make(FilesystemFactory::class),
                cache: $app->make('cache.store'),
                apiKey: config('video.sand.api_key'),
                baseUrl: (string) config('video.sand.base_url'),
                disk: (string) config('video.veo.disk'),
                timeoutSeconds: (int) config('video.sand.timeout'),
                uploadTimeoutSeconds: (int) config('video.sand.upload_timeout'),
                maxBytes: (int) config('video.sand.max_bytes'),
                downloadHosts: (array) config('video.sand.download_hosts'),
                rateLimits: (array) config('video.sand.rate_limit'),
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
