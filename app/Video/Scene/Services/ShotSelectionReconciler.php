<?php

declare(strict_types=1);

namespace App\Video\Scene\Services;

use App\Models\VideoRender;
use App\Models\VideoShot;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\Video\SceneClipDispatchService;

/**
 * Whether a finished render may take the place of the clip of its shot on its own. Every render of the moto clip flow
 * freezes review_before_use (ShotIntentService::SELECTION_REVIEW) and never reaches this check; a render that froze no
 * such policy belongs to a removed flow and stays a candidate.
 */
final class ShotSelectionReconciler
{
    private const RULE_VERSION = 'shot-selection-v1';

    /** @var string the reason a render of a removed flow is never chosen on its own */
    public const RETIRED_FLOW = 'legacy_flow_retired';

    public function __construct(
        private readonly VideoRenderRepositoryInterface $renders,
    ) {}

    /**
     * @return array{status: 'valid'|'stale'|'needs_confirmation', reasons: list<string>, fingerprint: string}
     */
    public function verdict(VideoShot $shot, ?VideoRender $render = null): array
    {
        $render ??= $shot->video_render_id === null
            ? null
            : $this->renders->findRender($shot->video_render_id);
        $reasons = [];
        $needsConfirmation = false;
        $evidence = [
            'rule_version' => self::RULE_VERSION,
            'shot_id' => (string) $shot->id,
            'render' => $render === null ? null : [
                'id' => (string) $render->id,
                'shot_id' => (string) $render->shot_id,
                'purpose' => (string) $render->execution_purpose,
                'status' => $render->execution_status?->value,
                'artifact_path' => (string) $render->artifact_path,
                'artifact_hash' => (string) $render->primary_artifact_hash,
            ],
        ];

        if ($render === null) {
            return $this->result('stale', ['selected_render_missing'], $evidence);
        }

        if ((string) $render->shot_id !== (string) $shot->id
            || (string) $render->execution_purpose !== SceneClipDispatchService::PURPOSE_PRODUCTION
            || $render->execution_status !== RenderStatus::SUCCEEDED) {
            $reasons[] = 'selected_render_not_usable';
        }

        if (trim((string) $render->artifact_path) === ''
            || preg_match('/^[a-f0-9]{64}$/', (string) $render->primary_artifact_hash) !== 1) {
            $reasons[] = 'selected_artifact_unverifiable';
        }

        $request = json_decode((string) $render->render_request_json, true);

        if (! is_array($request)) {
            $evidence['request'] = null;

            return $reasons === []
                ? $this->result('needs_confirmation', ['render_snapshot_missing'], $evidence)
                : $this->result('stale', array_values(array_unique($reasons)), $evidence);
        }

        $evidence['request'] = [
            'compiled_prompt' => $request['compiled_prompt']['prompt'] ?? null,
            'motion_spec_hash' => $request['motion_spec_hash'] ?? null,
            'source_artifact_id' => $request['source_artifact_id'] ?? null,
            'source_scene_id' => $request['source_artifact']['scene_id'] ?? null,
            'end_artifact_id' => $request['end_frame']['artifact_id'] ?? null,
            'end_scene_id' => $request['end_frame']['scene_id'] ?? null,
        ];

        // A render that reaches this check froze no review_before_use: it was made by the removed scene, storyboard or
        // film-segment flow, whose sources (screenplay, scene plan, scene keyframes) are no longer read. It stays a
        // candidate and is never chosen on its own.
        return $this->result('stale', array_values(array_unique([...$reasons, self::RETIRED_FLOW])), $evidence);
    }

    public static function motionSpecHash(VideoShot $shot): string
    {
        $spec = $shot->spec_json ?? [];

        return hash('sha256', (string) json_encode([
            'motion' => $spec['motion'] ?? [],
            'camera' => $spec['camera'] ?? [],
            'duration_seconds' => $spec['duration_seconds'] ?? null,
            'from_state_id' => $shot->from_state_id,
            'to_state_id' => $shot->to_state_id,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  'valid'|'stale'|'needs_confirmation'  $status
     * @param  list<string>  $reasons
     * @return array{status: 'valid'|'stale'|'needs_confirmation', reasons: list<string>, fingerprint: string}
     */
    private function result(string $status, array $reasons, array $evidence): array
    {
        return [
            'status' => $status,
            'reasons' => $reasons,
            'fingerprint' => hash('sha256', json_encode(
                $evidence,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )),
        ];
    }
}
