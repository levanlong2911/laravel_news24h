<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Video3DStudio;
use App\Models\Video3DStudioPreset;
use App\Models\Video3DStudioRender;
use App\Models\Video3DStudioRevision;
use App\Repositories\Eloquent\Video3DModelRepository;
use App\Services\Video\Location\LocationEnvironmentService;
use App\Video\Moto3D\Moto3DAssetCatalog;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\Moto3DExportRunner;
use App\Video\Moto3D\Moto3DModelDraft;
use App\Video\Moto3D\Moto3DPartGeometryBindings;
use App\Video\Moto3D\Moto3DProceduralModelBuilder;
use App\Video\Moto3D\Moto3DProcessLauncher;
use App\Video\Moto3D\Moto3DPropCatalog;
use App\Video\Moto3D\Moto3DShotDraft;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Moto3D\Moto3DStudioInteractions;
use App\Video\Moto3D\Moto3DTolerances;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The 3D animation studio of a project ("Dựng video 3D" on the screen "Tham chiếu 3D"):
 * draft → save revision (the server compiles the draft with scripts/moto3d/studio-compile.mjs — the code the editor previews
 * with — and freezes the draft, the plans, the 3D model and the catalog hashes) → render (the capture page in sequence mode,
 * the export executor and FFmpeg of the other 3D renders) → MP4.
 *
 * Rules: a draft is saved only over the version the page showed (409 otherwise); a revision is never changed and a new
 * save makes the next one; a render reads only its revision (never the draft being edited); a render request with the
 * same revision, output and scope returns the render that is queued, running or done instead of starting a second; a
 * failed or cancelled one may be tried again as the next attempt. PHP checks ids, formats and the contract of the
 * catalogs; what a scene means is checked by the compiler and the engine.
 *
 * A scene plays in a kit of the studio catalog, or in an approved environment of the project (scene.environment: the
 * background with the id and hash of the build it was chosen from). A choice that is no longer the approved one is refused
 * with the scene named, never replaced by a kit; a revision freezes the environments it was compiled with, and every
 * output of it is made from those.
 */
final class Video3DStudioService
{
    public const CAMERA_CATALOG = 'resources/ai/camera/CameraShotCatalog-1.2.0.json';

    public const STUDIO_CATALOG = 'resources/ai/studio/StudioSceneCatalog-1.10.0.json';

    public const COMPILER = 'scripts/moto3d/studio-compile.mjs';

    public const TOLERANCES = 'resources/ai/moto/3d/Moto3DTolerances-1.0.0.json';

    public const DRAFT_FORMAT = 'studio-draft';

    /** @var int the largest draft accepted, in bytes */
    public const MAX_DRAFT_BYTES = 400_000;

    /** @var int the status of a save refused because the draft changed since the page read it */
    public const CONFLICT = 409;

    /** @var string the directory of the work of a render, under storage/app */
    public const WORK_DIR = 'video-3d-studio';

    public function __construct(
        private readonly Video3DModelRepository $models,
        private readonly Video3DSourceService $sources,
        private readonly Moto3DExportRunner $runner,
        private readonly Moto3DProcessLauncher $launcher,
        private readonly LocationEnvironmentService $environments,
        private readonly Moto3DPartGeometryBindings $geometryBindings,
    ) {}

    /**
     * @return array{camera: array, studio: array, environment: array, pins: array<string, string>} the catalogs the editor and the compiler read, as documents, with their sha256
     */
    public function catalogs(): array
    {
        $released = Moto3DEnvironmentCatalog::released(self::environmentHash());
        $studio = self::document(self::STUDIO_CATALOG);
        $behaviorHash = self::studioBehaviorHash($studio);

        return [
            'camera' => self::document(self::CAMERA_CATALOG),
            'studio' => $studio,
            'environment' => $released['document'],
            'interactions' => ['behaviors' => array_values(array_filter(Moto3DBehaviorCatalog::document($behaviorHash)['behaviors'], static fn (array $b): bool => in_array($b['id'], ['walk_to', 'observe', 'present_subject', 'receive_object', 'carry_place', 'mount_vehicle', 'ride_off', 'ride_in_stop', 'fasten'], true))), 'props' => Moto3DPropCatalog::document()['props']],
            'pins' => [
                'camera_catalog' => self::fileHash(self::CAMERA_CATALOG),
                'studio_catalog' => self::fileHash(self::STUDIO_CATALOG),
                'environment_catalog' => self::environmentHash(),
            ],
        ];
    }

    /** @return array{items: array<string, array<string, mixed>>, problem: ?string} the approved environments of the project a scene may play in, by background (LocationEnvironmentService::inUse()), or why there are none */
    public function projectEnvironments(string $projectId): array
    {
        try {
            return ['items' => $this->environments->inUse($projectId), 'problem' => null];
        } catch (RuntimeException $e) {
            return ['items' => [], 'problem' => $e->getMessage()];
        }
    }

    /** @return list<Video3DStudio> the builds of a project, the last edited first */
    public function studios(string $projectId): array
    {
        return Video3DStudio::query()->where('project_id', $projectId)->orderByDesc('updated_at')->get()->all();
    }

    public function studio(string $projectId, string $studioId): Video3DStudio
    {
        return Video3DStudio::query()->where('project_id', $projectId)->whereKey($studioId)->first() ?? throw new RuntimeException('Không tìm thấy bản dựng này trong dự án.');
    }

    /** A new build that starts from a sequence of the camera catalog (the motorcycle showcase), in the studio kit. */
    public function create(string $projectId, string $title, ?string $actorId): Video3DStudio
    {
        $title = trim($title) === '' ? 'Bản dựng 3D' : mb_substr(trim($title), 0, 160);

        return Video3DStudio::query()->create([
            'project_id' => $projectId, 'title' => $title, 'draft_json' => json_encode(self::starterDraft($title), JSON_UNESCAPED_UNICODE),
            'draft_version' => 1, 'created_by' => $actorId, 'updated_by' => $actorId,
        ]);
    }

    /**
     * Saves the draft over the version the page showed.
     *
     * @throws RuntimeException code CONFLICT when the draft changed since; a draft that is not a studio draft
     */
    public function saveDraft(string $projectId, string $studioId, string $draftJson, int $expectedVersion, ?string $actorId): Video3DStudio
    {
        $draft = self::parseDraft($draftJson);
        $studio = $this->studio($projectId, $studioId);
        $updated = Video3DStudio::query()->whereKey($studio->id)->where('draft_version', $expectedVersion)->update([
            'draft_json' => $draftJson, 'draft_version' => $expectedVersion + 1, 'title' => mb_substr((string) ($draft->title ?? $studio->title), 0, 160) ?: $studio->title,
            'updated_by' => $actorId, 'updated_at' => now(),
        ]);
        if ($updated !== 1) {
            throw new RuntimeException('Bản dựng đã được sửa ở nơi khác sau khi trang này mở — tải lại để không ghi đè thay đổi đó.', self::CONFLICT);
        }

        return $studio->fresh();
    }

    /**
     * Compiles a draft against the current model and catalogs without saving anything (the preview of the editor).
     *
     * @return array<string, mixed> the result of studio-compile.mjs with the model it compiled against
     */
    public function compile(string $projectId, string $draftJson): array
    {
        self::parseDraft($draftJson);
        $model = $this->model($projectId);

        return $this->runCompiler($projectId, $draftJson, $model) + ['model' => $model['pin']];
    }

    /**
     * Freezes the saved draft as the next revision: compiled on the server, with the model and the catalog hashes pinned.
     *
     * @return array{revision: Video3DStudioRevision, result: array<string, mixed>}
     *
     * @throws RuntimeException code CONFLICT when the draft changed since the page read it; with the problems when a scene does not compile
     */
    public function saveRevision(string $projectId, string $studioId, int $expectedVersion, ?string $actorId): array
    {
        $studio = $this->studio($projectId, $studioId);
        if ($studio->draft_version !== $expectedVersion) {
            throw new RuntimeException('Bản dựng đã được sửa ở nơi khác sau khi trang này mở — tải lại trước khi lưu phiên bản.', self::CONFLICT);
        }
        $model = $this->model($projectId);
        $draft = json_decode((string) $studio->draft_json, true);
        $environments = $this->sceneEnvironments($projectId, $draft);
        $snapshot = self::snapshot($draft) + ['design_parts' => $this->designParts($projectId), 'project_environments' => $environments];
        $result = $this->runCompiler($projectId, (string) $studio->draft_json, $model, $snapshot);
        if (! ($result['ok'] ?? false)) {
            $messages = array_map(static fn (array $p): string => (string) $p['message'], $result['problems'] ?? []);
            throw new RuntimeException("Chưa lưu được phiên bản:\n- ".implode("\n- ", $messages ?: ['bộ biên dịch không trả kết quả']));
        }

        $revision = DB::transaction(function () use ($projectId, $studio, $draft, $environments, $result, $model, $actorId, $snapshot): Video3DStudioRevision {
            $locked = Video3DStudio::query()->whereKey($studio->id)->lockForUpdate()->first();
            if ($locked === null || $locked->draft_version !== $studio->draft_version) {
                throw new RuntimeException('Bản dựng đã được sửa trong lúc biên dịch — lưu lại phiên bản từ bản mới.', self::CONFLICT);
            }
            // Refused here too when another floor plan was approved while the scenes were compiled.
            $this->sceneEnvironments($projectId, $draft);
            $next = (int) Video3DStudioRevision::query()->where('studio_id', $studio->id)->max('revision') + 1;

            return Video3DStudioRevision::query()->create([
                'studio_id' => $studio->id, 'revision' => $next, 'draft_version' => $studio->draft_version, 'draft_json' => (string) $studio->draft_json,
                'compiled_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'model_json' => $model['json'], 'model_sha256' => $model['sha256'],
                'pins_json' => $this->catalogs()['pins'] + ['model' => $model['pin'] + ['id' => $model['id']], 'compiler' => $result['compiler'] ?? null, 'output' => $result['output'] ?? null]
                    + ($environments === [] ? [] : ['project_environments' => array_map(static fn (array $row): array => $row['pin'], $environments)]),
                'catalogs_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'created_by' => $actorId,
            ]);
        });

        return ['revision' => $revision, 'result' => $result];
    }

    /** @return list<Video3DStudioRevision> */
    public function revisions(string $projectId, string $studioId): array
    {
        $studio = $this->studio($projectId, $studioId);

        return Video3DStudioRevision::query()->where('studio_id', $studio->id)->orderByDesc('revision')->get(['id', 'studio_id', 'revision', 'draft_version', 'pins_json', 'created_by', 'created_at'])->all();
    }

    /** Read a frozen revision under the same project/studio boundary as drafts; opening it never mutates either. */
    public function revision(string $projectId, string $studioId, string $revisionId): Video3DStudioRevision
    {
        $studio = $this->studio($projectId, $studioId);

        return Video3DStudioRevision::query()->where('studio_id', $studio->id)->whereKey($revisionId)->first()
            ?? throw new RuntimeException('Không tìm thấy phiên bản này của bản dựng.');
    }

    /** @return list<Video3DStudioPreset> the camera shots this person saved */
    public function presets(string $adminId): array
    {
        return Video3DStudioPreset::query()->where('admin_id', $adminId)->orderBy('label')->get()->all();
    }

    /**
     * Saves (or replaces, by label) a camera shot of this person over a preset of the camera catalog: only the keys the
     * catalog lets a saved shot set, and only parameters its base preset has.
     */
    public function savePreset(string $adminId, string $label, array $settings): Video3DStudioPreset
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 120) {
            throw new RuntimeException('Tên mẫu phải từ 1 đến 120 ký tự.');
        }
        $camera = self::document(self::CAMERA_CATALOG);
        $base = (string) ($settings['base'] ?? '');
        $preset = collect($camera['presets'])->firstWhere('id', $base) ?? throw new RuntimeException('Mẫu phải dựa trên một preset camera có trong thư viện.');
        $allowed = ['base', 'size', 'tempo', 'side', 'lens_mm', 'duration_ms', 'ease', 'params'];
        if (array_diff(array_keys($settings), $allowed) !== []) {
            throw new RuntimeException('Mẫu chỉ được đặt: '.implode(', ', $allowed).'.');
        }
        foreach (array_keys((array) ($settings['params'] ?? [])) as $key) {
            if ($key === 'type' || ! array_key_exists($key, $preset['motion'])) {
                throw new RuntimeException("Preset {$preset['label']} không có tham số {$key}.");
            }
        }
        if (isset($settings['size']) && ! in_array($settings['size'], $preset['sizes'], true)) {
            throw new RuntimeException("Cỡ cảnh {$settings['size']} không dùng cho preset {$preset['label']}.");
        }

        return Video3DStudioPreset::query()->updateOrCreate(['admin_id' => $adminId, 'label' => $label], ['base' => $base, 'settings_json' => $settings, 'catalog_version' => (string) $camera['version']]);
    }

    public function deletePreset(string $adminId, string $presetId): void
    {
        Video3DStudioPreset::query()->where('admin_id', $adminId)->whereKey($presetId)->delete();
    }

    /**
     * Requests a render of a revision: one output preset of the studio catalog, the whole build ("all") or one scene.
     * The render with the same key that is queued, running or done is returned as it is.
     */
    public function requestRender(string $projectId, string $studioId, string $revisionId, string $outputId, string $scope, ?string $actorId, bool $launch = true): Video3DStudioRender
    {
        $studio = $this->studio($projectId, $studioId);
        $revision = Video3DStudioRevision::query()->where('studio_id', $studio->id)->whereKey($revisionId)->first() ?? throw new RuntimeException('Không tìm thấy phiên bản này của bản dựng.');
        $snapshot = json_decode((string) $revision->catalogs_json, true);
        $outputs = $snapshot ? json_decode($snapshot['studio'], true)['outputs'] : self::document(self::STUDIO_CATALOG)['outputs'];
        if (! isset($outputs[$outputId])) {
            throw new RuntimeException('Không có đầu ra "'.$outputId.'".');
        }
        $scenes = array_column(json_decode((string) $revision->compiled_json, true)['shots'] ?? [], 'scene_id');
        if ($scope !== 'all' && ! in_array($scope, $scenes, true)) {
            throw new RuntimeException('Phiên bản này không có cảnh "'.$scope.'".');
        }
        $key = hash('sha256', implode('|', [$revision->id, $outputId, $scope]));

        $render = DB::transaction(function () use ($studio, $revision, $outputId, $scope, $key, $actorId): Video3DStudioRender {
            // Lock a row that exists even for the first attempt; an empty request-key query locks no row.
            Video3DStudio::query()->whereKey($studio->id)->lockForUpdate()->firstOrFail();
            $rows = Video3DStudioRender::query()->where('request_key', $key)->lockForUpdate()->orderByDesc('attempt')->get();
            $live = $rows->first(static fn (Video3DStudioRender $r): bool => in_array($r->status, Video3DStudioRender::LIVE, true));
            if ($live !== null) {
                return $live;
            }

            return Video3DStudioRender::query()->create([
                'studio_id' => $studio->id, 'revision_id' => $revision->id, 'output_id' => $outputId, 'scope' => $scope, 'request_key' => $key,
                'attempt' => (int) ($rows->max('attempt') ?? 0) + 1, 'status' => Video3DStudioRender::QUEUED, 'created_by' => $actorId,
            ]);
        });

        if ($render->wasRecentlyCreated) {
            $preparationLock = $this->renderLock($render->id);
            try {
                if (! flock($preparationLock, LOCK_EX)) {
                    throw new RuntimeException('Không khóa được lượt biên dịch render.');
                }
                // The plans of this render: compiled again from the frozen draft, model and catalogs for the output it asks, and
                // checked for that frame size and rate; a revision framed for another output is never rendered unchecked.
                try {
                    $variant = $this->compileForOutput($studio, $revision, $outputId);
                } catch (Throwable $e) {
                    $render->update(['status' => Video3DStudioRender::FAILED, 'error' => mb_substr('Không biên dịch được đầu ra: '.$e->getMessage(), 0, 4000), 'finished_at' => now()]);

                    return $render->fresh();
                }
                if (! ($variant['ok'] ?? false)) {
                    $messages = array_map(static fn (array $p): string => (string) $p['message'], $variant['problems'] ?? []);
                    $render->update(['status' => Video3DStudioRender::FAILED, 'error' => "Phiên bản chưa render được cho đầu ra {$outputId}:
- ".implode('
- ', $messages ?: ['bộ biên dịch không trả kết quả']), 'finished_at' => now()]);

                    return $render->fresh();
                }
                $render->update(['compiled_json' => json_encode($variant, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)]);
            } finally {
                flock($preparationLock, LOCK_UN);
                fclose($preparationLock);
            }
        }

        if ($launch && $render->wasRecentlyCreated) {
            try {
                $started = $this->launcher->launch(['video:3d-studio-render', $render->id], storage_path('logs/video-3d-studio.log'));
            } catch (Throwable) {
                $started = false;
            }
            if (! $started) {
                Video3DStudioRender::query()->whereKey($render->id)->where('status', Video3DStudioRender::QUEUED)->update([
                    'status' => Video3DStudioRender::FAILED, 'error' => 'Không khởi chạy được tiến trình render. Kiểm tra cấu hình PHP và quyền chạy tiến trình rồi thử lại.', 'finished_at' => now(),
                ]);

                return $render->fresh();
            }
        }

        return $render;
    }

    public function render(string $projectId, string $studioId, string $renderId): Video3DStudioRender
    {
        $studio = $this->studio($projectId, $studioId);

        return Video3DStudioRender::query()->where('studio_id', $studio->id)->whereKey($renderId)->first() ?? throw new RuntimeException('Không tìm thấy lượt render này.');
    }

    /** Asks a queued or running render to stop; the run sees it within a second and leaves no file. */
    public function cancel(string $projectId, string $studioId, string $renderId): Video3DStudioRender
    {
        $render = $this->render($projectId, $studioId, $renderId);
        Video3DStudioRender::query()->whereKey($render->id)->whereIn('status', [Video3DStudioRender::QUEUED, Video3DStudioRender::RUNNING])
            ->update(['status' => Video3DStudioRender::CANCELLED, 'error' => 'Đã hủy theo yêu cầu.', 'finished_at' => now()]);

        return $render->fresh();
    }

    /**
     * The input of the capture page of a render (sequence mode): the shots of its scope from the revision, each with the
     * pinned model, its plan, the environment catalog it pins and its studio look; cut into one another.
     *
     * @return array<string, mixed>
     */
    public function captureInput(string $renderId): array
    {
        $render = Video3DStudioRender::query()->whereKey($renderId)->first() ?? throw new RuntimeException('Không có lượt render này.');
        $revision = $render->revision;
        // Only what this render compiled for its own output (or, for a render made before that existed, the revision).
        $compiled = json_decode((string) ($render->compiled_json ?? $revision->compiled_json), true);
        $model = json_decode((string) $revision->model_json, true);
        $snapshot = json_decode((string) $revision->catalogs_json, true);
        $outputs = $snapshot ? json_decode($snapshot['studio'], true)['outputs'] : self::document(self::STUDIO_CATALOG)['outputs'];
        $output = $outputs[$render->output_id] ?? throw new RuntimeException('Đầu ra của lượt render không có trong catalog đã ghim.');
        $hash = (string) ($revision->pins_json['environment_catalog'] ?? '');
        if (! Moto3DEnvironmentCatalog::knows($hash)) {
            throw new RuntimeException('Thư viện bối cảnh 3D đã ghim của phiên bản không còn được hỗ trợ.');
        }
        $shots = [];
        foreach ($compiled['shots'] as $shot) {
            if ($render->scope !== 'all' && $shot['scene_id'] !== $render->scope) {
                continue;
            }
            $plan = $shot['plan'];
            $library = (string) $plan['environment']['catalog_sha256'];
            if (! Moto3DEnvironmentCatalog::knows($library)) {
                throw new RuntimeException('Thư viện bối cảnh 3D mà cảnh '.$shot['scene_id'].' đã ghim không còn được hỗ trợ.');
            }
            if ($plan['output']['width'] !== $output['width'] || $plan['output']['height'] !== $output['height'] || $plan['output']['fps'] !== $output['fps']) {
                throw new RuntimeException('Kế hoạch của cảnh '.$shot['scene_id'].' không được biên dịch cho đầu ra '.$render->output_id.'.');
            }
            $shots[] = [
                'shot_id' => $shot['scene_id'], 'model' => $model, 'plan' => $plan, 'execution' => $shot['execution'] ?? null, 'catalog' => true, 'catalog_sha256' => $library,
                'assets' => $shot['assets'] ?? null,
                'studio' => $shot['studio'], 'used_start_ms' => 0, 'used_duration_ms' => (int) $plan['output']['duration_ms'],
                'transition_in' => $shots === [] ? null : ['kind' => 'cut', 'effect' => 'straight', 'each_side_ms' => 0, 'colour' => null],
            ];
        }

        return ['mode' => 'sequence', 'preset' => ['width' => $output['width'], 'height' => $output['height'], 'fps' => $output['fps']], 'catalog' => true, 'catalog_sha256' => $hash, 'shots' => $shots] + ($compiled['libraries'] ?? []);
    }

    /** @return string the temporary signed URL of the capture page of a render */
    public function captureUrl(string $projectId, string $renderId, int $seconds): string
    {
        return rtrim((string) config('video.moto3d.capture_base_url'), '/').URL::temporarySignedRoute('video-projects.3d-studio-capture', now()->addSeconds($seconds + 600), ['id' => $projectId, 'render' => $renderId], false);
    }

    /**
     * Runs a queued render to its end (artisan video:3d-studio-render, a background process): capture every frame of its
     * scope on the capture page, encode the MP4 with the output preset, keep it on the artifact disk with its sha256.
     */
    public function run(string $renderId): Video3DStudioRender
    {
        $lock = $this->renderLock($renderId);
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return Video3DStudioRender::query()->findOrFail($renderId);
            }

            return $this->runLocked($renderId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The same OS lock is used by recovery: a live worker is never reclaimed just for slow frames. */
    private function renderLock(string $renderId)
    {
        if (! Str::isUuid($renderId)) {
            throw new RuntimeException('Mã render không hợp lệ.');
        }
        $dir = storage_path('app/video-3d-studio-locks');
        File::ensureDirectoryExists($dir);
        $lock = fopen($dir.DIRECTORY_SEPARATOR.$renderId.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Không mở được khóa tiến trình render.');
        }

        return $lock;
    }

    /**
     * Fail abandoned attempts only after acquiring their worker lock. Lock files deliberately remain on disk to avoid
     * two processes locking different inodes. This single-host renderer requires a shared locking filesystem.
     */
    public function recover(int $olderThanSeconds = 600): int
    {
        $cutoff = now()->subSeconds(max(300, $olderThanSeconds));
        $recovered = 0;
        $rows = Video3DStudioRender::query()->where(static function ($query): void {
            $query->whereIn('status', [Video3DStudioRender::QUEUED, Video3DStudioRender::RUNNING])
                ->orWhere(static fn ($cancelled) => $cancelled->where('status', Video3DStudioRender::CANCELLED)->whereNull('progress_json->cleanup_done'));
        })
            ->where('updated_at', '<', $cutoff)->orderBy('updated_at')->limit(50)->get();
        foreach ($rows as $row) {
            $lock = $this->renderLock($row->id);
            try {
                if (! flock($lock, LOCK_EX | LOCK_NB)) {
                    continue;
                }
                $changed = Video3DStudioRender::query()->whereKey($row->id)->where('status', $row->status)->where('updated_at', '<', $cutoff)->update([
                    'status' => $row->status === Video3DStudioRender::CANCELLED ? Video3DStudioRender::CANCELLED : Video3DStudioRender::FAILED,
                    'error' => $row->status === Video3DStudioRender::CANCELLED ? $row->error : 'Tiến trình render đã dừng trước khi hoàn tất. Có thể thử lại từ revision đã lưu.',
                    'finished_at' => $row->finished_at ?? now(), 'updated_at' => now(),
                    'progress_json' => array_merge($row->progress_json ?? [], ['cleanup_done' => true]),
                ]);
                if ($changed !== 1) {
                    continue;
                }
                $work = storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR.DIRECTORY_SEPARATOR.$row->id);
                $root = realpath(storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR));
                $resolved = realpath($work);
                if ($resolved !== false && $root !== false && str_starts_with($resolved, $root.DIRECTORY_SEPARATOR) && ! is_link($work)) {
                    File::deleteDirectory($resolved);
                }
                if (Str::isUuid($row->studio_id)) {
                    Storage::disk((string) config('video.moto3d.disk'))->delete('studio/'.$row->studio_id.'/'.$row->id.'.mp4');
                }
                $recovered++;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return $recovered;
    }

    private function runLocked(string $renderId): Video3DStudioRender
    {
        $claimed = Video3DStudioRender::query()->whereKey($renderId)->where('status', Video3DStudioRender::QUEUED)->update(['status' => Video3DStudioRender::RUNNING, 'started_at' => now(), 'progress_json' => ['stage' => 'launch', 'frame' => 0]]);
        $render = Video3DStudioRender::query()->findOrFail($renderId);
        if ($claimed !== 1) {
            return $render;
        }
        $work = storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR.DIRECTORY_SEPARATOR.$render->id);
        File::ensureDirectoryExists($work);
        $lastCheck = 0.0;
        $cancelled = static function () use ($render, &$lastCheck): bool {
            if (microtime(true) - $lastCheck < 1) {
                return false;
            }
            $lastCheck = microtime(true);

            return Video3DStudioRender::query()->whereKey($render->id)->value('status') === Video3DStudioRender::CANCELLED;
        };

        try {
            $input = $this->captureInput($render->id);
            $fps = (int) $input['preset']['fps'];
            $total = array_sum(array_column($input['shots'], 'used_duration_ms'));
            $frames = intdiv($total * $fps, 1000);
            $projectId = (string) $render->studio->project_id;
            $seconds = (int) config('video.moto3d.timeouts.total_seconds') * max(1, (int) ceil($total / 10000));
            $lastSave = 0.0;
            $capture = $this->runner->capture([
                'mode' => 'sequence', 'url' => $this->captureUrl($projectId, $render->id, $seconds), 'out' => $work,
                'width' => (int) $input['preset']['width'], 'height' => (int) $input['preset']['height'], 'frames' => $frames, 'total_seconds' => $seconds,
            ], static function (array $event) use ($render, $frames, &$lastSave): bool {
                if (microtime(true) - $lastSave > 1.5) {
                    $lastSave = microtime(true);
                    Video3DStudioRender::query()->whereKey($render->id)->where('status', Video3DStudioRender::RUNNING)->update(['progress_json' => ['stage' => $event['stage'] ?? ($event['event'] ?? 'frames'), 'frame' => (int) ($event['frame'] ?? 0), 'frames' => $frames]]);
                }

                return true;
            }, static fn (): bool => ! $cancelled());
            if ($capture['stopped']) {
                return $render->fresh();
            }
            if (! $capture['ok']) {
                throw new RuntimeException('Bộ dựng 3D không dựng được video ('.$capture['code'].'): '.$capture['message']);
            }
            Video3DStudioRender::query()->whereKey($render->id)->update(['progress_json' => ['stage' => 'encode', 'frame' => $frames, 'frames' => $frames]]);
            $preset = array_merge((array) config('video.moto3d.preset'), $input['preset']);
            $mp4 = $work.DIRECTORY_SEPARATOR.'video.mp4';
            $encoded = $this->runner->encode($work, $frames, $preset, $mp4, (int) config('video.moto3d.timeouts.encode_seconds'), static fn (): bool => ! $cancelled());
            if ($encoded['stopped']) {
                return $render->fresh();
            }
            if (! $encoded['ok']) {
                throw new RuntimeException('FFmpeg không ghép được video ('.$encoded['code'].'): '.$encoded['message']);
            }
            $path = 'studio/'.$render->studio_id.'/'.$render->id.'.mp4';
            $disk = Storage::disk((string) config('video.moto3d.disk'));
            $stream = fopen($mp4, 'rb');
            $disk->put($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            $succeeded = Video3DStudioRender::query()->whereKey($render->id)->where('status', Video3DStudioRender::RUNNING)->update([
                'status' => Video3DStudioRender::SUCCEEDED, 'file_path' => $path, 'file_sha256' => hash_file('sha256', $mp4), 'frames' => $frames,
                'progress_json' => ['stage' => 'done', 'frame' => $frames, 'frames' => $frames], 'finished_at' => now(),
            ]);
            if ($succeeded !== 1) {
                // Cancelled while the file was being stored: the render keeps no file.
                $disk->delete($path);
            }
        } catch (Throwable $e) {
            Video3DStudioRender::query()->whereKey($render->id)->where('status', Video3DStudioRender::RUNNING)->update(['status' => Video3DStudioRender::FAILED, 'error' => mb_substr($e->getMessage(), 0, 4000), 'finished_at' => now()]);
        } finally {
            File::deleteDirectory($work);
        }

        return $render->fresh();
    }

    /** @return ?string the absolute path of the MP4 of a succeeded render */
    public function file(Video3DStudioRender $render): ?string
    {
        if ($render->status !== Video3DStudioRender::SUCCEEDED || $render->file_path === null) {
            return null;
        }
        $disk = Storage::disk((string) config('video.moto3d.disk'));

        return $disk->exists($render->file_path) ? $disk->path($render->file_path) : null;
    }

    /**
     * The 3D model a build renders: the model in use of the project when one is selected, else the procedural model built
     * from the approved design now (a preview: not approved, named as such in the pins).
     *
     * @return array{json: string, sha256: string, id: string, pin: array<string, mixed>}
     */
    public function model(string $projectId): array
    {
        $selected = $this->models->selectedOfProject($projectId);
        if ($selected !== null && $selected->getRawOriginal('manifest_json') !== null) {
            $json = (string) $selected->getRawOriginal('manifest_json');

            return ['json' => $json, 'sha256' => hash('sha256', $json), 'id' => (string) $selected->id, 'pin' => ['source' => 'selected', 'id' => (string) $selected->id, 'revision' => $selected->revision, 'model_sha256' => $selected->model_sha256]];
        }
        $sources = $this->sources->forModel($projectId);
        if (! $sources['ready']) {
            throw new RuntimeException('Chưa có mô hình 3D để dựng: '.implode(' ', $sources['missing']));
        }
        $draft = Moto3DModelDraft::build($projectId, 1, $sources['design']['data'], $sources['sources'], $sources['source_fingerprint']);
        $built = Moto3DProceduralModelBuilder::build($draft, $sources['design']['data'], $this->geometryBindings->catalog());
        if (! $built['check']['ok']) {
            throw new RuntimeException('Chưa dựng được mô hình 3D từ thiết kế: '.implode(' | ', $built['check']['errors']));
        }
        $json = (string) json_encode($built['document'], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return ['json' => $json, 'sha256' => hash('sha256', $json), 'id' => 'procedural:'.$built['build']['build_key'], 'pin' => ['source' => 'procedural_preview', 'build_key' => $built['build']['build_key'], 'note' => 'mô hình dựng bằng code từ thiết kế đã duyệt, chưa được duyệt làm mô hình đang dùng']];
    }

    /**
     * @param  array{json: string, sha256: string, id: string}  $model
     * @return array<string, mixed> the result of the compiler
     */
    private function runCompiler(string $projectId, string $draftJson, array $model, ?array $snapshot = null, ?string $outputId = null): array
    {
        $snapshot ??= self::snapshot(json_decode($draftJson, true));
        $environments = $snapshot['project_environments'] ?? $this->sceneEnvironments($projectId, json_decode($draftJson, true));
        if ($outputId !== null) {
            $draft = json_decode($draftJson, false);
            $draft->output = (object) ['preset' => $outputId];
            $draftJson = (string) json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        $dir = storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR.DIRECTORY_SEPARATOR.'compile-'.Str::uuid());
        File::ensureDirectoryExists($dir);
        try {
            $designParts = $snapshot['design_parts'] ?? $this->designParts($projectId);
            $job = '{"draft":'.$draftJson.',"model":'.$model['json'].',"design_parts":'.json_encode($designParts, JSON_UNESCAPED_UNICODE).',"model_id":'.json_encode($model['id']).',"model_sha256":'.json_encode('sha256:'.$model['sha256'])
                .',"project_id":'.json_encode($projectId).',"catalogs":{"environment":'.Moto3DEnvironmentCatalog::released($snapshot['environment_sha256'])['json']
                .',"environment_sha256":'.json_encode($snapshot['environment_sha256']).',"camera":'.$snapshot['camera']
                .',"studio":'.$snapshot['studio'].',"studio_sha256":'.json_encode('sha256:'.hash('sha256', $snapshot['studio'])).',"tolerances":'.$snapshot['tolerances']
                .',"project":'.self::projectCatalog($environments).'}}';
            file_put_contents($dir.DIRECTORY_SEPARATOR.'job.json', $job);
            $process = new Process([(string) config('video.moto3d.node_bin', 'node'), base_path(self::COMPILER), $dir.DIRECTORY_SEPARATOR.'job.json', $dir.DIRECTORY_SEPARATOR.'result.json'], base_path());
            $process->setTimeout(180);
            $process->run();
            $file = $dir.DIRECTORY_SEPARATOR.'result.json';
            if (! $process->isSuccessful() || ! is_file($file)) {
                throw new RuntimeException('Bộ biên dịch bản dựng không chạy được: '.mb_substr(trim($process->getErrorOutput()), -600));
            }
            $result = json_decode((string) file_get_contents($file), true);
            if (! is_array($result)) {
                throw new RuntimeException('Bộ biên dịch bản dựng trả kết quả không đọc được.');
            }

            $scenes = array_column(json_decode($draftJson, true)['scenes'], null, 'id');
            foreach ($result['shots'] as &$shot) {
                $scene = $scenes[$shot['scene_id']];
                if (! empty($scene['interactions']) || ! empty($scene['resources']) || array_filter($scene['actions'] ?? [], static fn (array $a): bool => ($a['kind'] ?? '') === 'tap' && ! empty($a['contact_point'])) !== []) {
                    try {
                        $libraries = $snapshot['interaction_libraries'] ?? [];
                        $behaviorHash = $libraries['behaviors_sha256'] ?? null;
                        // A revision recompiles with the library it froze, even when no released file has that hash any more.
                        if (is_string($behaviorHash) && is_array($libraries['behaviors'] ?? null)) {
                            Moto3DBehaviorCatalog::remember($behaviorHash, $libraries['behaviors']);
                        }
                        if ($libraries !== self::interactionLibraries($behaviorHash)) {
                            throw new RuntimeException('Thư viện thực thi đã đổi so với revision; không tự thay hành vi của bản đã lưu.');
                        }
                        $executed = Moto3DStudioInteractions::compile($shot['plan'], $scene, json_decode($model['json'], true), $behaviorHash, $shot['studio']);
                        $shot['plan'] = $executed['plan'];
                        $shot['execution'] = $executed['execution'];
                        $shot['derivations'] = $executed['derivations'] ?? [];
                        foreach ($shot['derivations'] as $derived) {
                            $result['notes'][] = $derived + ['scene' => $shot['scene_id']];
                        }
                        $result['libraries'] = $libraries;
                        foreach ($executed['problems'] as $problem) {
                            $problem['scene'] = $shot['scene_id'];
                            if (($problem['severity'] ?? 'error') === 'error') {
                                $result['problems'][] = $problem;
                                $result['ok'] = false;
                            } else {
                                $result['notes'][] = $problem;
                            }
                        }
                    } catch (RuntimeException $e) {
                        $result['ok'] = false;
                        $result['problems'][] = ['scene' => $shot['scene_id'], 'code' => 'studio.interaction', 'message' => $e->getMessage()];
                    }
                }
                $pins = $snapshot['character_assets'][$shot['scene_id']] ?? null;
                if ($pins !== null) {
                    $problems = Moto3DAssetCatalog::pinProblems($pins);
                    if ($problems !== []) {
                        throw new RuntimeException(Moto3DAssetCatalog::text($problems));
                    }
                    $shot['assets'] = $pins;
                }
            }
            unset($shot);

            return $result;
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * @return object the draft, when it is a studio draft within the size limit
     *
     * @throws RuntimeException otherwise
     */
    public static function parseDraft(string $json): object
    {
        if (strlen($json) > self::MAX_DRAFT_BYTES) {
            throw new RuntimeException('Bản dựng quá lớn.');
        }
        $draft = json_decode($json, false);
        if (! is_object($draft) || ($draft->format ?? null) !== self::DRAFT_FORMAT || ! is_array($draft->scenes ?? null)) {
            throw new RuntimeException('Bản dựng không đúng định dạng studio-draft.');
        }

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, array<string, mixed>> what each background a scene of the draft plays in is built from, by background (LocationEnvironmentService::inUse()); nothing is read for a draft that only uses kits
     *
     * @throws RuntimeException naming the scene whose environment is no longer the approved one
     */
    private function sceneEnvironments(string $projectId, array $draft): array
    {
        $chosen = array_filter(array_column((array) ($draft['scenes'] ?? []), 'environment', 'id'));
        if ($chosen === []) {
            return [];
        }
        $inUse = $this->environments->inUse($projectId);
        $used = [];
        foreach ($chosen as $scene => $choice) {
            $background = is_array($choice) && is_string($choice['background'] ?? null) ? $choice['background'] : '';
            $pin = $inUse[$background]['pin'] ?? null;
            if ($pin === null || array_intersect_key($pin, ['environment_id' => true, 'manifest_sha256' => true]) != array_diff_key($choice, ['background' => true])) {
                throw new RuntimeException("Cảnh {$scene}: mặt bằng {$background} đã chọn không còn là bản đang dùng của dự án — chọn lại bối cảnh cho cảnh này.");
            }
            $used[$background] = $inUse[$background];
        }

        return $used;
    }

    /**
     * @param  array<string, array<string, mixed>>  $environments  sceneEnvironments()
     * @return string the JSON the compiler reads them from: the environments by background, typed as a plan holds them, and every library they pin by its hash
     */
    private static function projectCatalog(array $environments): string
    {
        $libraries = [];
        foreach ($environments as &$environment) {
            $hash = $environment['view']['catalog_sha256'];
            $libraries[$hash] ??= json_encode($hash).':'.Moto3DEnvironmentCatalog::released($hash)['json'];
            $environment['view'] = Moto3DStructure::plan(['schema_version' => Moto3DShotDraft::SCHEMA_VERSION_LAYOUT, 'environment' => $environment['view']])->environment;
        }
        unset($environment);

        return '{"environments":'.Moto3DStructure::encode((object) $environments).',"catalogs":{'.implode(',', $libraries).'}}';
    }

    /** @return array<string, mixed> the draft of a new build: the motorcycle showcase of the camera catalog in the studio kit */
    public static function starterDraft(string $title): array
    {
        $camera = self::document(self::CAMERA_CATALOG);
        $sequence = collect($camera['sequences'])->firstWhere('id', 'motorcycle_showcase');
        $labels = ['Toàn xe', 'Bánh và phanh trước', 'Động cơ', 'Thân xe', 'Đuôi xe', 'Trên nhìn xuống'];
        $scenes = [];
        foreach ($sequence['shots'] as $i => $shot) {
            $presetDuration = collect($camera['presets'])->firstWhere('id', $shot['preset'])['duration_ms'];
            $scenes[] = ['id' => sprintf('S%02d', $i + 1), 'label' => $labels[$i] ?? $shot['preset'], 'duration_ms' => $presetDuration, 'kit' => 'studio', 'light_set' => null,
                'vehicle' => ['present' => true, 'mark' => 'center'], 'characters' => [], 'actions' => [], 'props' => [],
                'camera' => array_filter(['preset' => $shot['preset'], 'aim' => $shot['aim'], 'size' => $shot['size'] ?? null, 'side' => $shot['side'] ?? null, 'params' => $shot['params'] ?? null], static fn ($v): bool => $v !== null)];
        }

        return ['format' => self::DRAFT_FORMAT, 'version' => 1, 'title' => $title, 'output' => ['preset' => '16x9_1080p24'], 'look' => 'design_materials', 'materials' => [], 'scenes' => $scenes];
    }

    /**
     * @return array{camera: string, studio: string, tolerances: string, environment_sha256: string} the catalogs a revision is compiled with, as the text of their files, so the revision pins them whole
     */
    public static function snapshot(array $draft = []): array
    {
        $assets = [];
        // Studio 1.8.0 maps the chosen person ("Nam"/"Nữ") to the asset release it draws with (the textured 1.2.0 people).
        $people = (array) (self::document(self::STUDIO_CATALOG)['character_assets'] ?? []);
        foreach ($draft['scenes'] ?? [] as $scene) {
            $bindings = [];
            foreach ($scene['characters'] ?? [] as $person) {
                $asset = $person['asset'] ?? 'character.neutral_male';
                if (! in_array($asset, ['character.neutral_male', 'character.neutral_female'], true)) {
                    throw new RuntimeException('Mẫu nhân vật không được hỗ trợ: '.json_encode($asset));
                }
                $bindings[] = ['target' => 'character:'.$person['id'], 'asset' => (string) ($people[$asset] ?? $asset)];
            }
            if ($bindings !== []) {
                $assets[$scene['id']] = Moto3DAssetCatalog::pins($bindings, ['initial_state' => ['characters' => $scene['characters']]], null);
            }
        }

        return [
            'character_assets' => $assets,
            'interaction_libraries' => self::interactionLibraries(self::studioBehaviorHash()),
            'camera' => (string) file_get_contents(base_path(self::CAMERA_CATALOG)), 'studio' => (string) file_get_contents(base_path(self::STUDIO_CATALOG)),
            'tolerances' => (string) file_get_contents(base_path(self::TOLERANCES)), 'environment_sha256' => self::environmentHash(),
        ];
    }

    private static function interactionLibraries(?string $behaviorHash = null): array
    {
        $behaviorHash ??= Moto3DBehaviorCatalog::studioHash();

        return [
            'props' => Moto3DPropCatalog::document(), 'props_sha256' => Moto3DPropCatalog::sha256(),
            'behaviors' => Moto3DBehaviorCatalog::document($behaviorHash), 'behaviors_sha256' => Moto3DBehaviorCatalog::sha256($behaviorHash),
            'tolerances' => Moto3DTolerances::document(), 'tolerances_sha256' => Moto3DTolerances::sha256(),
        ];
    }

    /** New studio releases may choose a default behavior pin; frozen revisions retain their own library snapshot. */
    private static function studioBehaviorHash(?array $studio = null): string
    {
        $pin = ($studio ?? self::document(self::STUDIO_CATALOG))['behaviors'] ?? null;
        if ($pin === null) {
            return Moto3DBehaviorCatalog::studioHash();
        }
        $hash = is_array($pin) ? ($pin['sha256'] ?? '') : '';
        if ($pin !== Moto3DBehaviorCatalog::pin($hash)) {
            throw new RuntimeException('Bản ghim thư viện hành vi của studio không khớp bản phát hành.');
        }

        return $hash;
    }

    /** @return array<string, mixed> the compile of a revision for one output, from what the revision froze */
    private function compileForOutput(Video3DStudio $studio, Video3DStudioRevision $revision, string $outputId): array
    {
        $snapshot = json_decode((string) $revision->catalogs_json, true) ?: self::snapshot();
        $model = ['json' => (string) $revision->model_json, 'sha256' => (string) $revision->model_sha256, 'id' => (string) ($revision->pins_json['model']['id'] ?? 'pinned')];

        return $this->runCompiler((string) $studio->project_id, (string) $revision->draft_json, $model, $snapshot, $outputId);
    }

    /** @return list<array{id: mixed, surfaces: mixed}> the parts of the approved design with their surfaces (structured materials), [] when none is approved */
    private function designParts(string $projectId): array
    {
        try {
            $design = $this->sources->forModel($projectId)['design']['data'] ?? [];
            $palette = array_column($design['motorcycle']['palette'] ?? [], 'hex', 'id');

            return array_values(array_map(static fn (array $p): array => [
                'id' => $p['id'] ?? null,
                'surfaces' => array_map(static fn (array $s): array => $s + ['resolved_color' => $palette[$s['color_id'] ?? ''] ?? ($s['color_hex'] ?? null)], $p['surfaces'] ?? []),
            ], array_filter((array) ($design['parts'] ?? []), 'is_array')));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed> */
    private static function document(string $file): array
    {
        return json_decode((string) file_get_contents(base_path($file)), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function fileHash(string $file): string
    {
        return 'sha256:'.hash_file('sha256', base_path($file));
    }

    /** @return string the environment catalog the studio kits are instances of (Moto3DEnvironmentCatalog 1.1.0) */
    private static function environmentHash(): string
    {
        return 'sha256:'.hash_file('sha256', base_path(Moto3DEnvironmentCatalog::EXTENDED_FILE));
    }
}
