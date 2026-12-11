<?php

namespace App\Http\Controllers\Video;

use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\Inspiration\InspirationService;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\Script\ScriptService;
use App\Services\Video\Design\DesignService;
use App\Services\Video\VideoProjectOpenService;
use App\Video\Moto\MotoContract;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class VideoProjectController extends VideoController
{
    /** @var string the metadata key and value the removed VesselDesign::isDesignFirst() read: a project that names no workflow is design-first, as every project of the cleanup was */
    private const WORKFLOW_KEY = 'workflow';

    private const DESIGN_FIRST = 'design_first_v1';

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

    public function show(Request $request, string $id)
    {
        $project = app(VideoProjectRepositoryInterface::class)->getById($id);

        if ($project === null) {
            return redirect()->route('video-projects.index')
                ->with('error', __('messages.project_not_found'));
        }

        $this->authorizeProject($project);

        // Reading and running are apart: every design-first project shows its stored DNA, design, model sheet and script as
        // before (the panels read them through the history readers); only a project whose category runs the moto workflow may
        // run a step — any other (yacht, no category) is told it belongs to a removed flow, and the server refuses its runs
        // (RetiredWorkflow, VideoWorkflowLive, the queued jobs).
        $designFirst = ($project->metadata_json[self::WORKFLOW_KEY] ?? self::DESIGN_FIRST) === self::DESIGN_FIRST;

        if (! self::motoWorkflow($project)) {
            session()->now('error', self::RETIRED_FLOW);
        }

        return view('video-projects.anchor', [
            'route' => 'video-projects',
            'action' => 'video-projects-index',
            'menu' => 'menu-open',
            'active' => 'active',
            'project' => $project,
            'brief' => $brief = app(InspirationService::class)->panel($project->id),
            'dna' => $dna = app(DesignDnaService::class)->panel($project->id, $brief),
            'yacht' => $yacht = $designFirst ? app(DesignService::class)->panel($project->id, $dna) : null,
            'modelSheet' => $designFirst && $brief['phase_one'] ? app(ModelSheetService::class)->panel($project->id, (string) auth()->user()?->name, $yacht) : null,
            'scriptStep' => $designFirst && $brief['phase_one'] ? app(ScriptService::class)->panel(
                $project->id,
                is_string($request->query('script')) && Str::isUuid($request->query('script')) ? $request->query('script') : null,
            ) : null,
            'designFirst' => $designFirst,
        ]);
    }

    /** @return bool whether the category of the project's article maps to the moto workflow (video.superyacht.contracts.categories) */
    private static function motoWorkflow(VideoProject $project): bool
    {
        $slug = $project->article?->category?->slug;

        return is_string($slug) && MotoContract::is(config('video.superyacht.contracts.categories')[$slug] ?? null);
    }
}
