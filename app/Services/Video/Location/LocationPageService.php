<?php

declare(strict_types=1);

namespace App\Services\Video\Location;

use App\Enums\PlanningStageName;
use App\Models\Admin;
use App\Models\VideoProject;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\Anchor\AnchorService;
use App\Services\Video\LocationWriterService;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\SceneSourceService;
use Illuminate\Contracts\Container\Container;

/**
 * What the Locations screen shows (route video-projects.locations), read only: the project with everything its panel needs is
 * loaded in a fixed number of queries (AnchorService::buildReadContext()), and the panel is drawn from that one read.
 */
final class LocationPageService
{
    private const ACTION = 'spec.locations';

    public function __construct(
        private readonly Container $container,
        private readonly AnchorService $anchorService,
    ) {}

    public function getProject(string $projectId, ?Admin $viewer): ?VideoProject
    {
        return $this->anchorService->getProject($projectId, $viewer);
    }

    /**
     * @param  ?string  $stageId  a run picked on the page
     * @return array{step: array<string, mixed>, scenesSupported: bool}
     */
    public function getPageData(VideoProject $project, ?string $stageId): array
    {
        $context = $this->buildContext($project, $stageId);

        return $this->anchorService->within($context, fn (): array => ModelSheetService::readOnce(fn (): array => [
            'step' => $this->container->make(LocationWriterService::class)->panelFromContext($context, $stageId),
            'scenesSupported' => $this->container->make(SceneSourceService::class)->supports($context->projectId()),
        ]));
    }

    public function buildContext(VideoProject $project, ?string $stageId): AnchorReadContext
    {
        return $this->anchorService->buildReadContext(
            project: $project,
            scriptId: null,
            plans: [PlanningStageName::LOCATIONS],
            additionalActions: [self::ACTION],
            viewedStageId: $stageId,
        );
    }
}
