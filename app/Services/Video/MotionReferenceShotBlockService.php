<?php

namespace App\Services\Video;

use App\Models\Video3DShotPlan;
use App\Models\VideoRender;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Moto\MotoClipPlanBuilder;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * The block "Tham chiếu chuyển động 3D" of one shot on the screen "Tham chiếu 3D", read only (block()), from what is stored: the
 * approved sources as their runs left them, the 3D plans with the gate they were stored with, the exports and the clip settings.
 * Nothing is planned, compiled or checked again here; every action of the block runs its full checks itself. A part that cannot be
 * read is its reason alone, never an error page.
 */
final class MotionReferenceShotBlockService
{
    /** @var list<string> what the block shows of the sources of the shot (Video3DSourceService::forDisplay()) */
    private const SOURCES = ['ready', 'missing', 'gaps', 'location_id', 'environment_fingerprint', 'plate', 'characters', 'shot_token', 'scene_token', 'source_fingerprint'];

    /**
     * @param  Video3DTaskSupport  $support  whether the 3D module and the project can use it
     * @param  Video3DSourceService  $sources  the approved sources of the shot
     * @param  Video3DShotPlanRepositoryInterface  $plans  the 3D plans of the shot
     * @param  VideoRenderRepositoryInterface  $renders  the exports of the shot and the clips made from them
     * @param  VideoReviewDecisionRepositoryInterface  $decisions  the content decisions of those clips
     * @param  MotoClipSourceService  $clipSources  the clip settings of the shot
     */
    public function __construct(
        private readonly Video3DTaskSupport $support,
        private readonly Video3DSourceService $sources,
        private readonly Video3DShotPlanRepositoryInterface $plans,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
        private readonly MotoClipSourceService $clipSources,
    ) {}

    /**
     * @param  string  $shotId  a shot of the approved shot plan, SCnn_SHnn
     * @return array{panel: array<string, mixed>, exports: list<array<string, mixed>>, clip: ?array<string, mixed>, clip_problem: ?string} panel(), every export of the shot newest first (Video3DRenderService::progressOf()) and clip()
     */
    public function block(string $projectId, string $shotId): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotId): array {
            $panel = $this->panel($projectId, $shotId);

            if (! $panel['supported']) {
                return ['panel' => $panel, 'exports' => [], 'clip' => null, 'clip_problem' => null];
            }

            $exports = $this->renders->motionReferenceHistory($projectId, $shotId)
                ->map(static fn (VideoRender $render): array => Video3DRenderService::progressOf($render))->values()->all();

            try {
                return ['panel' => $panel, 'exports' => $exports, 'clip' => $this->clip($projectId, $shotId), 'clip_problem' => null];
            } catch (RuntimeException $e) {
                return ['panel' => $panel, 'exports' => $exports, 'clip' => null, 'clip_problem' => $e->getMessage()];
            } catch (Throwable $e) {
                report($e);

                return ['panel' => $panel, 'exports' => $exports, 'clip' => null, 'clip_problem' => 'Không đọc được thiết lập clip của '.$shotId.': '.$e->getMessage()];
            }
        });
    }

    /**
     * @return array<string, mixed> the plans of the shot: supported, error, shot_id, sources (SOURCES and shot {purpose, camera} of the approved shot), model (the 3D model in use, null without one), in_use and latest (document(), null without a plan) and revisions (Video3DShotService::view() of every plan, newest first); not supported with the reason when they cannot be read
     */
    private function panel(string $projectId, string $shotId): array
    {
        try {
            $offline = Video3DTaskSupport::offline();

            if ($offline !== null) {
                throw new RuntimeException($offline);
            }

            $this->support->workflow($projectId);
        } catch (RuntimeException $e) {
            return self::unsupported($shotId, $e->getMessage());
        }

        try {
            $history = $this->plans->shotPlanHistory($projectId, $shotId);
            $performed = $history->reject(static fn (Video3DShotPlan $plan): bool => Video3DShotService::isLayoutOnly($plan))->pluck('source_fingerprint')->all();
            $sources = $this->sources->forDisplay($projectId, $shotId, $performed);
            $fingerprint = $sources['source_fingerprint'];
            $inUse = $this->document($projectId, $history->firstWhere('is_selected', true), $fingerprint);
            $latest = $history->first();

            return [
                'supported' => true,
                'error' => null,
                'shot_id' => $shotId,
                'sources' => array_intersect_key($sources, array_flip(self::SOURCES)) + ['shot' => array_intersect_key((array) ($sources['shot'] ?? []), array_flip(['purpose', 'camera']))],
                'model' => $sources['model'],
                'in_use' => $inUse,
                'latest' => $inUse !== null && $inUse['id'] === (string) $latest->id ? $inUse : $this->document($projectId, $latest, $fingerprint),
                'revisions' => $history->map(static fn (Video3DShotPlan $plan): array => Video3DShotService::view($plan, $fingerprint, false))->values()->all(),
            ];
        } catch (Throwable $e) {
            report($e);

            return self::unsupported($shotId, 'Không đọc được trạng thái kế hoạch chuyển động 3D của '.$shotId.': '.$e->getMessage());
        }
    }

    /** @return array<string, mixed> the panel of a shot whose 3D plans are not shown, with the reason */
    private static function unsupported(string $shotId, string $error): array
    {
        return ['supported' => false, 'error' => $error, 'shot_id' => $shotId, 'sources' => null, 'model' => null, 'in_use' => null, 'latest' => null, 'revisions' => []];
    }

    /**
     * @param  ?Video3DShotPlan  $entry  a plan of shotPlanHistory()
     * @param  ?string  $fingerprint  the fingerprint of the sources of the shot now, null when they are not all approved
     * @return ?array<string, mixed> Video3DShotService::view() of that plan with its documents plan and execution, the problems that keep it from being used (storedProblems()) and the checks it was stored as not performing; null for no plan
     */
    private function document(string $projectId, ?Video3DShotPlan $entry, ?string $fingerprint): ?array
    {
        $plan = $entry === null ? null : $this->plans->findForProject($projectId, (string) $entry->id);

        return $plan === null ? null : Video3DShotService::view($plan, $fingerprint, false) + [
            'plan' => $plan->plan_json,
            'execution' => $plan->execution_json,
            'problems' => self::storedProblems($plan),
            'not_performed' => (array) ($plan->validation_json['build']['not_performed'] ?? []),
        ];
    }

    /**
     * @return list<array<string, mixed>> why a stored plan cannot be used now. A plan with an execution is stored only once it passed the gate, so what is left to look at is whether the libraries it was compiled against are still the ones in use; the gate runs in full when the plan is previewed, approved or exported. A plan without an execution is held to the gate of its document
     */
    private static function storedProblems(Video3DShotPlan $plan): array
    {
        $execution = $plan->execution_json;

        if (! is_array($execution)) {
            return Video3DShotService::problems($plan);
        }

        $libraries = Video3DTaskSupport::libraryPins($execution);

        if (CanonicalJson::encode($libraries) === CanonicalJson::encode(array_intersect_key((array) ($execution['pins'] ?? []), $libraries))) {
            return [];
        }

        return Video3DTaskSupport::executionProblems($execution, [
            'plan_id' => (string) $plan->id,
            'plan_sha256' => (string) $plan->plan_sha256,
            'model_id' => (string) $plan->model_id,
            'model_sha256' => (string) $plan->vehicleModel?->model_sha256,
            'source_fingerprint' => (string) $plan->source_fingerprint,
            'execution_sha256' => $plan->execution_sha256,
        ], $plan->plan_json, $plan->vehicleModel?->manifest_json, $plan->validation_json['execution'] ?? null);
    }

    /**
     * @return array{stage: array{id: string, content_hash: string}, revision: int, motion: string, mode: string, chosen: ?string, offer: ?array{value: string, available: bool, reason: ?string}, blocked: ?string, pairs: list<array<string, mixed>>} what the Render video screen holds of the shot: the approved shot plan and the settings revision its settings form is held to, the way and the input chosen now, the motion reference chosen, whether the policy offers the input video_3d, why that reference blocks the clip and pairs()
     *
     * @throws RuntimeException when the clip settings of the shot cannot be read (MotoClipSourceService::storedChoice())
     */
    private function clip(string $projectId, string $shotId): array
    {
        $read = $this->clipSources->storedChoice($projectId, $shotId);
        $settings = $read['settings'];
        $aspect = (string) ($read['source']['context']['aspect_ratio'] ?? '');
        $models = $this->clipSources->executionModels($read['execution']);
        $choices = MotoClipSelectionService::choices(MotoClipPlanBuilder::options($read['execution'], $models, $aspect), $settings, $read['execution']);
        $blocked = $read['video_3d'] === null ? null : MotoClipPlanBuilder::motionReferenceBlocked($read['execution'], $settings, $models, $aspect, MotoClipPlanService::media(), $read['video_3d'], 'Shot '.$shotId);

        return [
            'stage' => ['id' => $read['source']['stage_id'], 'content_hash' => $read['source']['token']['content_hash']],
            'revision' => (int) $settings['revision'],
            'motion' => $choices['motion'],
            'mode' => $choices['mode'],
            'chosen' => is_string($settings['source_3d_render_id'] ?? null) ? $settings['source_3d_render_id'] : null,
            'offer' => collect($choices['inputs'])->firstWhere('value', MotoClipPlanBuilder::VIDEO_3D),
            'blocked' => str_starts_with((string) ($blocked['code'] ?? ''), 'motion_reference_') ? (string) $blocked['message'] : null,
            'pairs' => $this->pairs($projectId, $shotId, array_column($models, 'label', 'id')),
        ];
    }

    /**
     * @param  array<string, string>  $labels  the label of every model the policy offers, by id
     * @return list<array{render_id: string, reference_id: string, attempt_no: int, at: ?string, model_label: string, technical: array<string, mixed>, content: array<string, mixed>, file_url: ?string}> the AI clips of the shot made from a motion reference, newest first, each with the reference it was made from
     */
    private function pairs(string $projectId, string $shotId, array $labels): array
    {
        $clips = $this->renders->clipsOfMotionReferences($projectId, $shotId);
        $decisions = $clips->isEmpty() ? new Collection : $this->decisions->findShotDecisions($clips->pluck('shot_id')->unique()->values())
            ->keyBy(static fn ($decision): string => (string) ($decision->metadata_json['render_id'] ?? $decision->metadata_json['selected_render_id'] ?? ''));

        return $clips->map(static function (VideoRender $clip) use ($projectId, $labels, $decisions): array {
            $request = (array) (json_decode((string) $clip->render_request_json, true)['moto_clip'] ?? []);
            $model = (string) ($request['render']['model'] ?? $request['capability']['model_id'] ?? '');
            $technical = MotoClipSelectionService::technical($clip);
            $passed = $technical['state'] === 'passed';

            return [
                'render_id' => (string) $clip->id,
                'reference_id' => (string) $request['source_video']['render_id'],
                'attempt_no' => (int) $clip->attempt_no,
                'at' => $clip->created_at?->format('Y-m-d H:i'),
                'model_label' => $labels[$model] ?? ($model !== '' ? $model : (string) $clip->model),
                'technical' => $technical,
                'content' => MotoClipSelectionService::content($passed ? $decisions->get((string) $clip->id) : null, (string) $clip->shot?->video_render_id === (string) $clip->id, $technical['state']),
                'file_url' => $passed && (string) $clip->artifact_path !== '' ? route('video-projects.scene-clip-file', [$projectId, $clip->id]) : null,
            ];
        })->values()->all();
    }
}
