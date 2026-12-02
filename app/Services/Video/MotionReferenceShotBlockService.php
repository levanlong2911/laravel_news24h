<?php

namespace App\Services\Video;

use App\Services\Video\ModelSheet\ModelSheetService;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The block "Tham chiếu chuyển động 3D" of one shot on the screen "Tham chiếu 3D", read only (block()). A part that cannot be read
 * is its reason alone, never an error page.
 */
final class MotionReferenceShotBlockService
{
    /**
     * @param  Video3DShotService  $video3DShotService  the 3D plans of the shot
     * @param  Video3DRenderService  $video3DRenderService  the exports of the shot
     * @param  RenderVideoService  $renderVideoService  what the Render video screen holds of the shot
     */
    public function __construct(
        private readonly Video3DShotService $video3DShotService,
        private readonly Video3DRenderService $video3DRenderService,
        private readonly RenderVideoService $renderVideoService,
    ) {}

    /**
     * The block of one shot (blocks() of that shot alone), as its block reads it again after an action.
     *
     * @return array{panel: array<string, mixed>, exports: list<array<string, mixed>>, clip: ?array<string, mixed>, clip_problem: ?string}
     */
    public function block(string $projectId, string $shotId): array
    {
        return $this->blocks($projectId, [$shotId])[$shotId];
    }

    /**
     * The blocks of several shots, in one chain of reads (ModelSheetService::readOnce()), so every approved source is checked once
     * for all of them:
     * 1. exportsOf(): every export of every shot, newest first, in one read (Video3DRenderService::historyOfShots());
     * 2. for each shot, planPanel(): its 3D plans (Video3DShotService::panel(); the sources the shots share are read once);
     * 3. for each shot, clip(): what the Render video screen holds of it (RenderVideoService::motionReferenceClip()).
     *
     * @param  list<string>  $shotIds  shots of the approved shot plan, SCnn_SHnn
     * @return array<string, array{panel: array<string, mixed>, exports: list<array<string, mixed>>, clip: ?array<string, mixed>, clip_problem: ?string}> by shot id
     */
    public function blocks(string $projectId, array $shotIds): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotIds): array {
            $exports = $this->exportsOf($projectId, $shotIds);
            $blocks = [];

            foreach ($shotIds as $shotId) {
                $panel = $this->planPanel($projectId, $shotId);
                $clip = $this->clip($projectId, $shotId);
                $blocks[$shotId] = ['panel' => $panel, 'exports' => $exports[$shotId] ?? [], 'clip' => $clip['clip'], 'clip_problem' => $clip['problem']];
            }

            return $blocks;
        });
    }

    /** @return array<string, mixed> Video3DShotService::panel() of the shot; when it cannot be read, a panel that is not supported with the reason */
    private function planPanel(string $projectId, string $shotId): array
    {
        try {
            return $this->video3DShotService->panel($projectId, $shotId);
        } catch (Throwable $e) {
            report($e);

            return [
                'supported' => false,
                'error' => 'Không đọc được trạng thái kế hoạch chuyển động 3D của '.$shotId.': '.$e->getMessage(),
                'shot_id' => $shotId,
                'sources' => null,
                'model' => null,
                'in_use' => null,
                'latest' => null,
                'revisions' => [],
                'operation_id' => (string) Str::uuid(),
            ];
        }
    }

    /**
     * @param  list<string>  $shotIds
     * @return array<string, list<array<string, mixed>>> by shot id, every export of the shot, newest first; none when they cannot be read
     */
    private function exportsOf(string $projectId, array $shotIds): array
    {
        try {
            return $this->video3DRenderService->historyOfShots($projectId, $shotIds);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @return array{clip: ?array{stage: array{id: string, content_hash: string}, revision: int, motion: string, mode: string, chosen: ?string, offer: ?array<string, mixed>, blocked: ?string, pairs: list<array<string, mixed>>}, problem: ?string}
     * what the Render video screen holds of the shot for its block, read for that shot alone: the settings revision and the shot plan
     * its settings form is held to, the way and the input chosen now, the motion reference chosen, whether the policy offers the
     * input video_3d, the notice of a motion reference that blocks the clip (motionReferenceNotice()) and the AI clips made from a
     * motion reference (motionReferencePairs()); or, when it cannot be read, clip null and the reason in problem
     */
    private function clip(string $projectId, string $shotId): array
    {
        try {
            $settings = $this->renderVideoService->motionReferenceClip($projectId, $shotId);
        } catch (RuntimeException $e) {
            return ['clip' => null, 'problem' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            return ['clip' => null, 'problem' => 'Không đọc được thiết lập clip của '.$shotId.': '.$e->getMessage()];
        }

        return [
            'clip' => [
                'stage' => $settings['stage'],
                'revision' => $settings['revision'],
                'motion' => $settings['motion'],
                'mode' => $settings['mode'],
                'chosen' => $settings['chosen'],
                'offer' => $settings['offer'],
                'blocked' => self::motionReferenceNotice($settings['blocked']),
                'pairs' => self::motionReferencePairs($settings['history']),
            ],
            'problem' => null,
        ];
    }

    /**
     * @param  ?array{code: string, message: string}  $blocked  why the clip of the shot is not sent
     * @return ?string the message when the clip is blocked by its motion reference (a code motion_reference_*); null otherwise
     */
    private static function motionReferenceNotice(?array $blocked): ?string
    {
        if (! is_array($blocked) || ! str_starts_with((string) $blocked['code'], 'motion_reference_')) {
            return null;
        }

        return (string) $blocked['message'];
    }

    /**
     * @param  list<array<string, mixed>>  $attempts  every AI clip attempt of the shot, newest first
     * @return list<array{render_id: string, reference_id: string, attempt_no: int, at: mixed, model_label: string, technical: mixed, content: mixed, file_url: mixed}>
     * the attempts made from a motion reference (their request names source_video_render_id), each with the reference it was made from
     */
    private static function motionReferencePairs(array $attempts): array
    {
        $pairs = [];

        foreach ($attempts as $attempt) {
            $referenceId = $attempt['requested']['source_video_render_id'] ?? null;

            if (! is_string($referenceId)) {
                continue;
            }

            $pairs[] = [
                'render_id' => (string) $attempt['id'],
                'reference_id' => $referenceId,
                'attempt_no' => (int) $attempt['attempt_no'],
                'at' => $attempt['at'],
                'model_label' => (string) $attempt['model_label'],
                'technical' => $attempt['technical'],
                'content' => $attempt['content'],
                'file_url' => $attempt['file_url'],
            ];
        }

        return $pairs;
    }
}
