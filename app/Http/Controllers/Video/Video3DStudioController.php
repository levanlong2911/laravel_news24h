<?php

namespace App\Http\Controllers\Video;

use App\Models\Video3DStudio;
use App\Models\Video3DStudioRender;
use App\Services\Video\Video3DStudioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The block "Dựng video 3D" of the screen "Tham chiếu 3D" (routes video-projects.3d-studio*): every action answers JSON for
 * the script of the block (public/assets/js/video-3d-studio.js). Builds, drafts, revisions, saved camera shots and renders
 * are Video3DStudioService's; a refused action answers {message} with 409 when the page is out of date, else 422.
 */
class Video3DStudioController extends Video3DController
{
    /** 404 while the studio is switched off (video.moto3d.studio_enabled), then the checks of every 3D action. */
    protected function open(string $id): void
    {
        abort_unless((bool) config('video.moto3d.studio_enabled'), 404);
        parent::open($id);
    }

    /** The catalogs, the builds of the project and the camera shots the person saved. */
    public function state(Video3DStudioService $studio, string $id): JsonResponse
    {
        $this->open($id);

        try {
            $points = \App\Video\Moto3D\Moto3DStudioInteractions::modelPoints(json_decode($studio->model($id)['json'], true));
            $pointProblem = null;
        } catch (RuntimeException $e) {
            $points = [];
            $pointProblem = $e->getMessage();
        }

        return $this->json([
            'catalogs' => $studio->catalogs(),
            'model_points' => $points, 'model_points_problem' => $pointProblem,
            'project_environments' => $studio->projectEnvironments($id),
            'studios' => array_map(static fn (Video3DStudio $s): array => self::studioView($s), $studio->studios($id)),
            'presets' => array_map(static fn ($p): array => ['id' => $p->id, 'label' => $p->label, 'base' => $p->base, 'settings' => $p->settings_json, 'catalog_version' => $p->catalog_version], $studio->presets((string) $this->actorId())),
        ]);
    }

    public function create(Request $request, Video3DStudioService $studio, string $id): JsonResponse
    {
        $this->open($id);

        return $this->attempt(fn (): array => ['studio' => self::studioView($studio->create($id, (string) $request->input('title', ''), $this->actorId()))]);
    }

    /** One build with its draft, its revisions and its renders. */
    public function show(Video3DStudioService $studio, string $id, string $studioId): JsonResponse
    {
        $this->open($id);

        return $this->attempt(function () use ($studio, $id, $studioId): array {
            $record = $studio->studio($id, $studioId);

            return [
                'studio' => self::studioView($record) + ['draft' => json_decode((string) $record->draft_json, false)],
                'revisions' => array_map(static fn ($r): array => ['id' => $r->id, 'revision' => $r->revision, 'draft_version' => $r->draft_version, 'pins' => $r->pins_json, 'created_at' => (string) $r->created_at], $studio->revisions($id, $studioId)),
                'renders' => $record->renders()->limit(30)->get()->map(fn (Video3DStudioRender $r): array => $this->renderView($id, $r))->all(),
            ];
        });
    }

    public function saveDraft(Request $request, Video3DStudioService $studio, string $id, string $studioId): JsonResponse
    {
        $this->open($id);
        $form = $request->validate(['draft' => 'required|string', 'draft_version' => 'required|integer|min:1']);

        return $this->attempt(fn (): array => ['studio' => self::studioView($studio->saveDraft($id, $studioId, $form['draft'], (int) $form['draft_version'], $this->actorId()))]);
    }

    /** Compiles the draft the page holds against the current model and catalogs; saves nothing. */
    public function compile(Request $request, Video3DStudioService $studio, string $id): JsonResponse
    {
        $this->open($id);
        $form = $request->validate(['draft' => 'required|string']);

        return $this->attempt(fn (): array => ['result' => $studio->compile($id, $form['draft'])]);
    }

    /** The documents the editor previews a draft with: the compiled shots and the model, in the runtime form of the engine. */
    public function preview(Request $request, Video3DStudioService $studio, string $id): JsonResponse|HttpResponse
    {
        $this->open($id);
        $form = $request->validate(['draft' => 'required|string']);
        try {
            $result = $studio->compile($id, $form['draft']);
            $model = json_decode($studio->model($id)['json'], true);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->previewResponse([
            'result' => ['ok' => $result['ok'], 'problems' => $result['problems'], 'notes' => $result['notes'], 'output' => $result['output']],
            'shots' => array_map(static fn (array $shot): array => ['shot_id' => $shot['scene_id'], 'label' => $shot['label'], 'model' => $model, 'plan' => $shot['plan'], 'studio' => $shot['studio'], 'assets' => $shot['assets'] ?? null, 'execution' => $shot['execution'] ?? null, 'catalog' => true, 'catalog_sha256' => $shot['plan']['environment']['catalog_sha256']] + ($result['libraries'] ?? []), $result['shots']),
        ]);
    }

    public function saveRevision(Request $request, Video3DStudioService $studio, string $id, string $studioId): JsonResponse
    {
        $this->open($id);
        $form = $request->validate(['draft_version' => 'required|integer|min:1']);

        return $this->attempt(function () use ($studio, $id, $studioId, $form): array {
            $saved = $studio->saveRevision($id, $studioId, (int) $form['draft_version'], $this->actorId());

            return ['revision' => ['id' => $saved['revision']->id, 'revision' => $saved['revision']->revision], 'notes' => $saved['result']['notes'] ?? []];
        });
    }

    public function revision(Video3DStudioService $studio, string $id, string $studioId, string $revisionId): JsonResponse
    {
        $this->open($id);

        return $this->attempt(function () use ($studio, $id, $studioId, $revisionId): array {
            $revision = $studio->revision($id, $studioId, $revisionId);

            return ['revision' => ['id' => $revision->id, 'revision' => $revision->revision, 'draft' => json_decode((string) $revision->draft_json), 'pins' => $revision->pins_json]];
        });
    }

    public function requestRender(Request $request, Video3DStudioService $studio, string $id, string $studioId): JsonResponse
    {
        $this->open($id);
        $form = $request->validate(['revision_id' => 'required|uuid', 'output' => 'required|string|max:32', 'scope' => 'required|string|max:8']);

        return $this->attempt(fn (): array => ['render' => $this->renderView($id, $studio->requestRender($id, $studioId, $form['revision_id'], $form['output'], $form['scope'], $this->actorId()))]);
    }

    public function render(Video3DStudioService $studio, string $id, string $studioId, string $renderId): JsonResponse
    {
        $this->open($id);

        return $this->attempt(fn (): array => ['render' => $this->renderView($id, $studio->render($id, $studioId, $renderId))]);
    }

    public function cancel(Video3DStudioService $studio, string $id, string $studioId, string $renderId): JsonResponse
    {
        $this->open($id);

        return $this->attempt(fn (): array => ['render' => $this->renderView($id, $studio->cancel($id, $studioId, $renderId))]);
    }

    public function file(Request $request, Video3DStudioService $studio, string $id, string $studioId, string $renderId): HttpResponse
    {
        $this->open($id);
        try {
            $render = $studio->render($id, $studioId, $renderId);
        } catch (RuntimeException) {
            abort(404);
        }
        abort_unless($render->status === Video3DStudioRender::SUCCEEDED && $render->file_path !== null, 404);

        return $this->videoResponse($request, (string) config('video.moto3d.disk'), $render->file_path, 'dung-video-3d-'.$render->scope.'-'.$render->output_id.'.mp4');
    }

    public function savePreset(Request $request, Video3DStudioService $studio, string $id): JsonResponse
    {
        $this->open($id);
        $form = $request->validate(['label' => 'required|string|max:120', 'settings' => 'required|array']);

        return $this->attempt(fn (): array => ['preset' => $studio->savePreset((string) $this->actorId(), $form['label'], $form['settings'])->only(['id', 'label', 'base', 'settings_json'])]);
    }

    public function deletePreset(Video3DStudioService $studio, string $id, string $presetId): JsonResponse
    {
        $this->open($id);
        $studio->deletePreset((string) $this->actorId(), $presetId);

        return $this->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private static function studioView(Video3DStudio $studio): array
    {
        return ['id' => $studio->id, 'title' => $studio->title, 'draft_version' => $studio->draft_version, 'updated_at' => (string) $studio->updated_at];
    }

    /** @return array<string, mixed> */
    private function renderView(string $projectId, Video3DStudioRender $render): array
    {
        return [
            'id' => $render->id, 'revision_id' => $render->revision_id, 'output' => $render->output_id, 'scope' => $render->scope, 'attempt' => $render->attempt,
            'status' => $render->status, 'progress' => $render->progress_json, 'error' => $render->error, 'frames' => $render->frames,
            'file_url' => $render->status === Video3DStudioRender::SUCCEEDED ? route('video-projects.3d-studio-file', ['id' => $projectId, 'studio' => $render->studio_id, 'render' => $render->id]) : null,
            'created_at' => (string) $render->created_at, 'finished_at' => (string) $render->finished_at,
        ];
    }

    /** @param  callable(): array<string, mixed>  $action */
    private function attempt(callable $action): JsonResponse
    {
        try {
            return $this->json($action());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() === Video3DStudioService::CONFLICT ? 409 : 422);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => self::NO_STORE], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
