<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Models\VideoProject;
use RuntimeException;

final class MotoPipelineRelease
{
    public const KEY = 'moto_pipeline_release';

    public const LEGACY = 'harley-custom-legacy-v1';

    public const CINEMATIC = 'moto-cinematic-3s-v1';

    public const CINEMATIC_V2 = 'moto-cinematic-3s-v2';

    public const CINEMATIC_V3 = 'moto-cinematic-3s-v3';

    /** @var string the release whose design always has the five fixed roles and whose script one character for each, in their order */
    public const CINEMATIC_V4 = 'moto-cinematic-3s-v4';

    /** @var string the release whose design prompt agrees with the refs policy of MotoDesignRefs: refs name only ids the answer defines, and no text holds an id */
    public const CINEMATIC_V5 = 'moto-cinematic-3s-v5';

    /** @var string the release whose design tells seven stages, each physical one with the checkpoints it passes through (moto-design-v3); every later step reads the states through MotoDesignStates */
    public const CINEMATIC_V7 = 'moto-cinematic-3s-v7';

    /** @var string the release that extends the seven-stage release with the set design dossier (moto-locations-v4): Phase 5 designs the set of each place once and each plate as a use of it, and the scene, shot and video prompt steps read that design; its DNA, design and script revisions are those of the release it extends */
    public const CINEMATIC_V8 = 'moto-cinematic-3s-v8';

    /** @var string the release that extends the set design release with staged scenes (MotoScenes 3.1.0): every scene states its pace and the emotion it opens and ends on, read from the theme, spine and emotional goal of the script and staged in the measured space of its place, and the shot step is handed both; every other revision is that of the release it extends */
    public const CINEMATIC_V9 = 'moto-cinematic-3s-v9';

    /** @var string the key of the project metadata that keeps every change of release made to the project after it was pinned, oldest first */
    public const HISTORY_KEY = 'moto_pipeline_release_history';

    /** @var list<string> the releases of three-second takes made from references: every one runs the same eventful pipeline, each with its own catalogue of revisions and its own check policy */
    public const CINEMATIC_RELEASES = [self::CINEMATIC, self::CINEMATIC_V2, self::CINEMATIC_V3, self::CINEMATIC_V4, self::CINEMATIC_V5, self::CINEMATIC_V7, self::CINEMATIC_V8, self::CINEMATIC_V9];

    /** @return string the release the project pinned, the legacy release when it pinned none */
    public static function of(VideoProject $project): string
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        return is_string($pinned) && $pinned !== '' ? $pinned : self::LEGACY;
    }

    /** @var list<string> the fields of brief.direction the Phase 2 prompt of the cinematic release names; every one is sent as null, so the model decides it */
    public const DIRECTION_FIELDS = ['theme', 'form', 'materials', 'graphics', 'change_level', 'presentation'];

    public static function cinematic(VideoProject $project): bool
    {
        return in_array(self::of($project), self::CINEMATIC_RELEASES, true);
    }

    /**
     * @return bool whether the release of the project designs seven stages with checkpoints: its design_format, read from the pinned release alone like its policy, is moto-design-v3
     */
    public static function checkpointed(VideoProject $project): bool
    {
        return config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW.'.releases.'.self::of($project).'.design_format') === MotoContract::DESIGN_FORMAT_V3;
    }

    /**
     * @param  string  $step  the step whose check asks: script or shots
     * @return array<string, mixed> what the release of the project adds to the check policy of that step, pinned in the context of a run when the run is made; empty for a release that adds nothing, so a run made under it is checked as before
     */
    public static function policy(VideoProject $project, string $step): array
    {
        return (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW.'.releases.'.self::of($project).'.policy.'.$step, []);
    }

    /**
     * @return bool whether the release of the project plans its places as a location dossier (moto-locations-v3), read from the pinned release alone like its policy; a run keeps the format it was made with in its own context
     */
    public static function dossier(VideoProject $project): bool
    {
        return in_array(self::policy($project, 'locations')['format'] ?? null, [MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V4], true);
    }

    /**
     * @return bool whether the release of the project plans its places as a set design dossier (moto-locations-v4), read from the pinned release alone like its policy; such a release is also a dossier release, and a run keeps the format it was made with in its own context
     */
    public static function setDesign(VideoProject $project): bool
    {
        return (self::policy($project, 'locations')['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V4;
    }

    /**
     * @return ?array{body_duration_ms: int, shot_duration_ms: int, shots_max: int, events_max: int, shot_events_max: int, shot_people_max: int} the limits the release of the project sets for its film — the length of its main part after the edit, the source shots it is filmed in, the events of its script, and the events and people one shot shows — each read from the one place the release declares it; null for a release that sets none, so a run made under it is prepared and checked as before
     *
     * @throws RuntimeException when the release declares film limits without one of them as a positive whole number
     */
    public static function filmLimits(VideoProject $project): ?array
    {
        $film = self::policy($project, 'film');

        if ($film === []) {
            return null;
        }

        $limits = [
            'body_duration_ms' => $film['body_duration_ms'] ?? null,
            'shot_duration_ms' => MotoContract::SHOT_MS,
            'shots_max' => self::policy($project, 'shots')['shot_budget']['max'] ?? null,
            'events_max' => $film['script_events_max'] ?? null,
            'shot_events_max' => $film['shot_events_max'] ?? null,
            'shot_people_max' => $film['shot_people_max'] ?? null,
        ];

        foreach ($limits as $name => $value) {
            if (! is_int($value) || $value < 1) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai giới hạn phim nhưng {$name} không phải số nguyên dương — không gọi model.");
            }
        }

        return $limits;
    }

    /**
     * @param  bool|\Closure(): bool  $hasRuns  whether the project already ran Phase 2 under no pinned release; a closure is asked only when the project pinned none
     * @return string the release the project keeps: the one it pinned, the legacy release when it already ran, otherwise the configured release of new projects. Reads only, nothing is stored
     *
     * @throws RuntimeException when the configured release of new projects is not declared
     */
    public static function chosen(VideoProject $project, bool|\Closure $hasRuns): string
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        if (is_string($pinned) && $pinned !== '') {
            return $pinned;
        }

        $workflow = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW);
        $release = ($hasRuns instanceof \Closure ? $hasRuns() : $hasRuns) ? self::LEGACY : (string) ($workflow['default_release'] ?? self::LEGACY);

        if (! isset($workflow['releases'][$release])) {
            throw new RuntimeException("Release {$release} chưa được khai trong cấu hình moto — không ghim, không gọi model.");
        }

        return $release;
    }

    /**
     * @param  bool  $hasRuns  whether the project already ran Phase 2 under no pinned release
     * @return string the release chosen() gives, stored with the project when it pinned none; the caller holds the project as it is stored now, since every other key of its metadata is written back from this copy
     *
     * @throws RuntimeException when the configured release of new projects is not declared
     */
    public static function pin(VideoProject $project, bool $hasRuns): string
    {
        $release = self::chosen($project, $hasRuns);
        self::keep($project, $release);

        return $release;
    }

    /**
     * @param  string  $release  what chosen() gave for this project
     * @return ?array<string, mixed> the whole metadata of a project that pinned no release, with that release kept; null for a project that pinned one, which is not written. Writes nothing: the caller stores it
     */
    public static function withRelease(VideoProject $project, string $release): ?array
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        return ! is_string($pinned) || $pinned === '' ? [...(array) $project->metadata_json, self::KEY => $release] : null;
    }

    /** the release is stored with a project that pinned none; called by pin() from the repository that creates a project */
    private static function keep(VideoProject $project, string $release): void
    {
        if (($metadata = self::withRelease($project, $release)) !== null) {
            $project->forceFill(['metadata_json' => $metadata])->save();
        }
    }

    /**
     * @param  bool  $hasRuns  whether the project already ran Phase 2
     * @return ?string the release a project opened before the current default keeps when it pinned none: the legacy release when it already ran, otherwise the release new projects took before; null for a project that pinned one
     */
    public static function inherited(VideoProject $project, bool $hasRuns): ?string
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        if (is_string($pinned) && $pinned !== '') {
            return null;
        }

        $workflow = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW);

        return $hasRuns ? self::LEGACY : (string) ($workflow['previous_default_release'] ?? self::LEGACY);
    }

    /** @var array<string, array{stage: string, selection: ?string}> the steps a change of release may move: the phase whose revision the new release replaces, the planning stage of its runs and the project metadata key of its selection; the design has no selection of its own, its approval with the model sheet is what holds it. A set of locations is in use from the moment its text is approved, which the selection of backgrounds records: a project whose runs of locations were never put in use moves, its earlier runs stay as history and are read under the contract each pinned */
    private const MOVABLE = [
        'phase-3' => ['stage' => 'yacht_design', 'selection' => null],
        'phase-5' => ['stage' => 'locations', 'selection' => 'backgrounds_selection'],
        'phase-6' => ['stage' => 'scenes', 'selection' => 'scenes_selection'],
        'phase-7' => ['stage' => 'shots', 'selection' => 'shots_selection'],
    ];

    /** @var array<string, list<string>> the phases a change of release moves only for a project that never ran them, with the planning stages their runs are kept in: a run of any status, waiting, running, failed or finished, holds the phase */
    private const UNSTARTED = [
        'phase-1' => ['inspiration'],
        'phase-2' => ['design_dna'],
        'phase-4' => ['script'],
        'phase-8' => ['reference_review'],
        'phase-9' => ['keyframe_prompt'],
        'phase-10' => ['clip_plan', 'clip_prompt'],
        'phase-11' => ['film_plan'],
    ];

    /** @return list<string> the planning stages whose runs keep a project from moving while one waits or runs */
    public static function movableStages(): array
    {
        return array_values(array_unique(array_column(self::MOVABLE, 'stage')));
    }

    /**
     * @param  string  $to  the release the project moves to
     * @param  array<string, ?array<string, mixed>>  $rulesNow  for every phase of the workflow, the catalogue rule of the release the project has
     * @param  array<string, ?array<string, mixed>>  $rulesNext  the same for the release it moves to
     * @param  list<string>  $busy  the planning stages of the project with a run waiting or running
     * @param  bool  $designApproved  the design of the project was approved with its model sheet, read under the project lock
     * @param  ?list<string>  $ran  the planning stages the project has any run of, read under the project lock; null when the caller did not read them, and then a phase other than design, locations, scenes and shots never moves
     * @return list<string> why the project cannot move: it pinned no release, the release is not declared or does not extend the one it has, it replaces a phase other than design, locations, scenes and shots that the project already ran (or whose stages this code does not know), or a step it replaces is held — a design approved with its model sheet, a selection (for locations, a set whose text was approved or whose plates are in use) — or has a run in progress
     */
    public static function moveProblems(VideoProject $project, string $to, array $rulesNow, array $rulesNext, array $busy, bool $designApproved = false, ?array $ran = null): array
    {
        $workflow = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW);
        $pinned = $project->metadata_json[self::KEY] ?? null;

        if (! is_string($pinned) || $pinned === '') {
            return ['Dự án chưa ghim bản phát hành nào — ghim trước rồi mới chuyển.'];
        }

        if (! isset($workflow['releases'][$to])) {
            return ["Bản phát hành {$to} chưa được khai trong cấu hình moto."];
        }

        if (($workflow['releases'][$to]['extends'] ?? null) !== $pinned) {
            return ["{$to} không mở rộng trực tiếp {$pinned} — chỉ chuyển sang bản kế tiếp của bản dự án đang ghim."];
        }

        $problems = [];

        foreach (array_keys($rulesNow + $rulesNext) as $code) {
            if (($rulesNow[$code] ?? null) == ($rulesNext[$code] ?? null)) {
                continue;
            }

            $step = self::MOVABLE[$code] ?? null;

            if ($step === null) {
                $held = $ran === null || ! isset(self::UNSTARTED[$code]) ? null : array_values(array_intersect(self::UNSTARTED[$code], $ran));

                if ($held === null) {
                    $problems[] = "{$to} đổi revision của {$code} — nguồn đã có của dự án ở bước này sẽ không còn khớp; lệnh này chỉ chuyển Design, Locations, Scene và Shot.";
                } elseif ($held !== []) {
                    $problems[] = "{$to} đổi revision của {$code} và dự án đã có lượt ".implode(', ', $held).' ở bước này — nguồn đã có sẽ không còn khớp; bước này chỉ chuyển khi dự án chưa chạy nó.';
                }
            } elseif ($step['selection'] === null && $designApproved) {
                $problems[] = 'Bản thiết kế của dự án đã duyệt cùng model sheet — các bước sau đã dựng trên nó, không chuyển sang revision Design khác.';
            } elseif ($step['selection'] !== null && is_array($project->metadata_json[$step['selection']] ?? null)) {
                $problems[] = "Dự án đang chọn một bản {$step['stage']} — chuyển bản phát hành sẽ làm bản đó không dùng được.";
            } elseif (in_array($step['stage'], $busy, true)) {
                $problems[] = "Đang có lượt {$step['stage']} chờ hoặc đang chạy.";
            }
        }

        return $problems;
    }

    /**
     * @param  string  $to  the release the project keeps from now on
     * @param  string  $reason  why
     * @param  ?string  $actor  who decided
     * @return array{from: ?string, to: string, reason: string, actor: ?string, at: string} the change, stored with the project after the changes it had before; the caller checked moveProblems() or inherited() first
     */
    public static function record(VideoProject $project, string $to, string $reason, ?string $actor): array
    {
        $metadata = (array) $project->metadata_json;
        $pinned = $metadata[self::KEY] ?? null;
        $change = ['from' => is_string($pinned) && $pinned !== '' ? $pinned : null, 'to' => $to, 'reason' => $reason, 'actor' => $actor, 'at' => now()->toIso8601String()];
        $project->forceFill(['metadata_json' => [...$metadata, self::KEY => $to, self::HISTORY_KEY => [...array_values((array) ($metadata[self::HISTORY_KEY] ?? [])), $change]]])->save();

        return $change;
    }
}
