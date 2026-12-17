<?php

namespace App\Http\Controllers\Video;

use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Anchor\AnchorService;
use App\Services\Video\VideoProjectOpenService;
use App\Video\Moto\MotoContract;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class VideoProjectController extends VideoController
{
    public function store(string $articleId)
    {
        [$project, $reason] = app(VideoProjectOpenService::class)->open($articleId, $this->actor());

        if ($project === null) {
            return redirect()->route('article.index')->with('error', $reason);
        }

        return redirect()
            ->route('video-projects.anchor', $project->id)
            ->with('success', __('messages.add_success'));
    }

    public function index()
    {
        $projects = app(VideoProjectRepositoryInterface::class)->listAllWithCounts($this->actor());

        return view('video-projects.index', [
            'route' => 'video-projects',
            'action' => 'video-projects-index',
            'menu' => 'menu-open',
            'active' => 'active',
            'projects' => $projects,
        ]);
    }

    public function show(Request $request, string $id, AnchorService $anchorService)
    {
        $project = $anchorService->getProject($id, $this->actor());

        if ($project === null) {
            return redirect()->route('video-projects.index')
                ->with('error', __('messages.project_not_found'));
        }

        $this->authorizeProject($project);

        if (! self::motoWorkflow($project)) {
            session()->now('error', self::RETIRED_FLOW);
        }

        $scriptId = $request->query('script');

        if (! is_string($scriptId) || ! Str::isUuid($scriptId)) {
            $scriptId = null;
        }

        $data = $anchorService->getAnchorData($project, $scriptId, (string) auth()->user()?->name);

        return view('video-projects.anchor', $data);
    }

    /** @return bool whether the category of the project's article maps to the moto workflow (video.superyacht.contracts.categories) */
    private static function motoWorkflow(VideoProject $project): bool
    {
        $slug = $project->article?->category?->slug;

        return is_string($slug) && MotoContract::is(config('video.superyacht.contracts.categories')[$slug] ?? null);
    }
}
