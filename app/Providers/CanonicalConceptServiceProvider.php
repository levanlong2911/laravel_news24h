<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Admin\ClaudeWriterService;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\ClipPromptWriterService;
use App\Services\Video\KeyframePromptWriterService;
use App\Services\Video\LocationWriterService;
use App\Services\Video\ReferenceWriterService;
use App\Services\Video\SceneWriterService;
use App\Services\Video\Social\SocialContentService;
use App\Services\Video\ShotWriterService;
use App\Services\Video\Script\ScriptIdeaService;
use App\Services\Video\Script\ScriptService;
use App\Services\Video\Design\DesignService;
use App\Video\Concept\Orchestration\CanonicalConceptInputBuilder;
use App\Video\Concept\Support\Clock;
use App\Video\Concept\Support\SystemClock;
use App\Video\Inspiration\ClaudeInspirationAnalyst;
use App\Video\Llm\ClaudeStreamClient;
use App\Video\Llm\LlmClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class CanonicalConceptServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            Clock::class,
            SystemClock::class
        );

        $stream = static function (Application $app, string $override): ClaudeStreamClient {
            $settings = array_replace((array) config('video.claude_stream'), (array) config($override, []));

            return new ClaudeStreamClient(
                http: $app->make(HttpFactory::class),
                apiKey: (string) config('services.claude.key'),
                baseUrl: (string) config('canonical_concept.anthropic.base_url'),
                apiVersion: (string) config('services.claude.version'),
                idleTimeoutSeconds: (int) $settings['idle_timeout_seconds'],
                progressEverySeconds: (int) $settings['progress_every_seconds'],
                thinking: (array) $settings['thinking'],
                limiter: $app->make(ClaudeWriterService::class),
            );
        };

        $this->app->singleton(
            ClaudeInspirationAnalyst::class,
            static fn (Application $app): ClaudeInspirationAnalyst => new ClaudeInspirationAnalyst($stream($app, 'video.superyacht.inspiration_stream')),
        );

        $this->app->singleton(
            CanonicalConceptInputBuilder::class
        );

        $this->app->when(ScriptService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.superyacht.script.stream'));

        $this->app->when(ScriptIdeaService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.superyacht.script.stream'));

        $this->app->when(LocationWriterService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.superyacht.locations.stream'));

        $this->app->when(SceneWriterService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.moto.scenes.stream'));

        $this->app->when(ShotWriterService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.moto.shots.stream'));

        $this->app->when(ReferenceWriterService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.moto.reference.stream'));

        $this->app->when(KeyframePromptWriterService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.moto.keyframe_prompt.stream'));

        $this->app->when(ClipPromptWriterService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.moto.clip_prompt.stream'));

        $this->app->when(DesignDnaService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.superyacht.dna_stream'));

        $this->app->when(DesignService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.superyacht.design_stream'));

        // Phase 12: the model that writes and reviews a social package. The client is made with the service — opening
        // the screen builds it — and is called only when a person asks for a paid run.
        $this->app->when(SocialContentService::class)
            ->needs(LlmClient::class)
            ->give(static fn (Application $app): ClaudeStreamClient => $stream($app, 'video.social.stream'));
    }
}
