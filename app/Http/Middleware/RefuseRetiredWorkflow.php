<?php

namespace App\Http\Middleware;

use App\Services\Video\ProjectOwnershipService;
use App\Video\Moto\RetiredWorkflow;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tách quyền chạy khỏi quyền đọc ở lớp request: on a project of a retired workflow (RetiredWorkflow) every request that
 * writes — any method but GET and HEAD — is refused before its controller runs, so no run, render, approval or
 * publication starts from it. Reading its pages stays open; the stored history is shown by the history readers.
 *
 * Who may act is decided first, the way the controllers decide it: a project that does not exist, or that the signed-in
 * admin may not act on, goes on to its controller (404 / 403), so this check tells nothing about it. A reset (route name
 * ending in -reset) only closes a run that lost its worker and starts none, so it is left to its controller.
 */
class RefuseRetiredWorkflow
{
    public function handle(Request $request, Closure $next): Response
    {
        $projectId = $request->route('id');

        if ($request->isMethod('GET') || $request->isMethod('HEAD') || ! is_string($projectId) || $projectId === ''
            || str_ends_with((string) $request->route()?->getName(), '-reset')) {
            return $next($request);
        }

        $project = app(ProjectOwnershipService::class)->find($projectId);
        $actor = $request->user();

        if ($project === null || $actor === null || Gate::forUser($actor)->denies('update', $project)) {
            return $next($request);
        }

        $problem = RetiredWorkflow::problemOf($projectId);

        if ($problem === null) {
            return $next($request);
        }

        return $request->expectsJson()
            ? response()->json(['ok' => false, 'message' => $problem], 409)
            : back()->with('error', $problem);
    }
}
