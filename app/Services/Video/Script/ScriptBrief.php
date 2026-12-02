<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The script brief of a project — length, aspect ratio, platform and tone notes — that a person may set over the
 * defaults of the workflow: stored on the project, checked against the options of the workflow, read by every run.
 */
final class ScriptBrief
{
    public const KEY = 'script_brief';

    public function __construct(
        private readonly ScriptSourceService $sources,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /**
     * @param  array{video_length?: mixed, aspect_ratio?: mixed, platform?: mixed, tone_notes?: mixed}  $brief  empty values fall back to the default
     * @return array{0: bool, 1: string}
     */
    public function save(string $projectId, array $brief): array
    {
        try {
            $settings = $this->sources->workflowFor($projectId)['adapter']->settings();
        } catch (RuntimeException $e) {
            return [false, $e->getMessage()];
        }

        $override = array_filter(
            array_intersect_key($brief, $settings['brief']),
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );

        if (isset($override['video_length']) && is_numeric($override['video_length']) && (string) (int) $override['video_length'] === (string) $override['video_length']) {
            $override['video_length'] = (int) $override['video_length'];
        }

        $problems = self::problems($override + $settings['brief'], $settings['brief_options']);

        if ($problems !== []) {
            return [false, 'Brief không hợp lệ: '.implode('; ', $problems).'.'];
        }

        return DB::transaction(function () use ($projectId, $override): array {
            $project = $this->projects->lockProjectOrNull($projectId);

            if ($project === null) {
                return [false, 'Không tìm thấy dự án.'];
            }

            $metadata = $project->metadata_json ?? [];

            if ($override === []) {
                unset($metadata[self::KEY]);
            } else {
                $metadata[self::KEY] = $override;
            }

            $this->projects->saveLockedMetadata($project, $metadata);

            return [true, 'ok'];
        });
    }

    /**
     * @param  array<string, mixed>  $settings  ScriptWorkflow::settings()
     * @return array{video_length: int, aspect_ratio: string, platform: string, tone_notes: string} the brief a run of the project uses
     */
    public static function of(VideoProject $project, array $settings): array
    {
        $override = $project->metadata_json[self::KEY] ?? [];
        $brief = (is_array($override) ? array_intersect_key($override, $settings['brief']) : []) + $settings['brief'];
        $problems = self::problems($brief, $settings['brief_options']);

        if ($problems !== []) {
            throw new RuntimeException('Brief của dự án không hợp lệ: '.implode('; ', $problems).' — sửa brief trước khi viết kịch bản.');
        }

        return $brief;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private static function problems(array $brief, array $options): array
    {
        [$min, $max] = $options['video_length'];
        $problems = [];

        if (! is_int($brief['video_length'] ?? null) || $brief['video_length'] < $min || $brief['video_length'] > $max) {
            $problems[] = $min === $max ? "phim final cố định {$min} giây" : "thời lượng phải là số nguyên {$min}–{$max} giây";
        }

        if (! in_array($brief['aspect_ratio'] ?? null, $options['aspect_ratios'], true)) {
            $problems[] = 'tỷ lệ khung phải là '.implode(', ', $options['aspect_ratios']);
        }

        if (! is_string($brief['platform'] ?? null) || trim($brief['platform']) === '' || mb_strlen($brief['platform']) > (int) $options['platform_max']) {
            $problems[] = "nền tảng phải có chữ, tối đa {$options['platform_max']} ký tự";
        }

        if (! is_string($brief['tone_notes'] ?? null) || mb_strlen($brief['tone_notes']) > (int) $options['tone_notes_max']) {
            $problems[] = "ghi chú giọng điệu tối đa {$options['tone_notes_max']} ký tự";
        }

        return $problems;
    }
}
