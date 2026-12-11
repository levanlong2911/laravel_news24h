<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\VideoArtifact;
use App\Models\VideoFinal;
use App\Models\VideoPlanningStage;
use App\Models\VideoRender;
use App\Models\VideoRenderScene;

/** Stored output only, on the existing screens. Never prepares a run, derives a plan or rechecks an approval. */
final class VideoProjectHistoryService
{
    private const SECTIONS = [
        'scene' => ['title' => 'Scene và kế hoạch shot', 'stages' => ['scene_plan', 'scenes', 'shots', 'screenplay']],
        'reference' => ['title' => 'Ảnh tham chiếu', 'stages' => ['reference_prompt', 'reference_review', 'keyframe_prompt']],
        'render' => ['title' => 'Render video', 'stages' => ['clip_plan', 'clip_prompt']],
        'final' => ['title' => 'Final Composition', 'stages' => ['finalize', 'film_plan', 'film_edit_plan', 'film_qc_report']],
    ];

    /** Caller must authorize access to this project before reading its history. */
    public function screen(string $projectId, string $section): array
    {
        $definition = self::SECTIONS[$section] ?? throw new \InvalidArgumentException('Unknown history section.');
        $stages = VideoPlanningStage::query()->withoutSnapshot()->where('project_id', $projectId)
            ->whereIn('stage', $definition['stages'])->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(10, ['*'], 'history_page')->withQueryString();
        $rows = match ($section) {
            'scene' => VideoRenderScene::query()->where('project_id', $projectId)->orderBy('revision')->orderBy('scene_index')->orderBy('id')
                ->paginate(20, ['*'], 'records_page')->withQueryString(),
            'reference' => VideoArtifact::query()->where('project_id', $projectId)->where('artifact_type', 'image')->orderByDesc('created_at')->orderByDesc('id')
                ->paginate(12, ['*'], 'records_page')->withQueryString(),
            'render' => VideoRender::query()->where('render_kind', 'video')
                ->where('execution_purpose', '<>', 'motion_reference')
                ->where(static fn ($q) => $q
                ->whereHas('shot.session', static fn ($s) => $s->where('project_id', $projectId))
                ->orWhereHas('session', static fn ($s) => $s->where('project_id', $projectId))
                ->orWhereHas('designImage', static fn ($i) => $i->where('project_id', $projectId)))
                ->orderByDesc('created_at')->orderByDesc('id')->paginate(10, ['*'], 'records_page')->withQueryString(),
            'final' => VideoFinal::query()->whereHas('session', static fn ($s) => $s->where('project_id', $projectId))
                ->orderByDesc('created_at')->orderByDesc('id')->paginate(10, ['*'], 'records_page')->withQueryString(),
        };

        return ['id' => $projectId, 'history' => [
            'title' => $definition['title'], 'section' => $section, 'stages' => $stages, 'records' => $rows,
        ]];
    }

    public static function text(mixed $value): string
    {
        if (is_string($value)) {
            $decoded = json_decode($value);
            return json_last_error() === JSON_ERROR_NONE
                ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                : $value;
        }

        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
