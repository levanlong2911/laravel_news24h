<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Video3DModel;
use App\Models\Video3DShotPlan;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Media\ClipConcatenator;
use App\Video\Moto\Film\MotoFilmPlanBuilder;
use App\Video\Moto\MotoContract;
use App\Video\Moto3D\Moto3DAssetCatalog;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\Moto3DExportRunner;
use App\Video\Moto3D\Moto3DFilmShotSource;
use App\Video\Moto3D\Moto3DPropCatalog;
use App\Video\Moto3D\Moto3DShotDraft;
use App\Video\Moto3D\Moto3DShotSource;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Moto3D\Moto3DTolerances;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\Video\VideoRenderExecutionService;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The whole timeline of a project in 3D: the shots of the approved shot plan in their approved order, each with the part of it
 * the film keeps, the approved 3D plan in use for it (or the concrete reason it has none), the 3D model that plan pins, its
 * finished motion reference export and the transition into it. The order, the kept interval and the transition are the ones
 * the film is cut from (the approved shot plan, as MotoFilmEditPlan::default() reads it); the effect of a transition and the
 * length of a dip are the ones of the Phase 11 film policy. Nothing is retimed: a shot keeps its own duration and camera.
 * The timeline is ready only when every shot has an approved plan. Consecutive plans are compared by structure — the state a
 * shot ends in against the state the next one starts in — and every difference is listed as a fact, never judged.
 * The whole-timeline reference video joins the finished exports of the shots in order by stream copy (cuts only), is kept as a
 * file with its metadata in the 3D directory of the project and is listed from there: it is a reference, not a render row,
 * so nothing can take it for a film clip. Reading writes nothing and calls no model.
 * compose() makes the whole-timeline video of a run from the given finished export of every shot: by stream copy of their
 * files when every transition is a cut and every shot is used whole, else by rendering every frame of the whole timeline
 * again from the documents those exports pinned (the sequence capture page, the same state the preview shows: exact used
 * ranges, a dip as a colour over both sides, nothing stretched, looped or skipped), encoded and checked like a shot. The
 * continuity of the used ranges is compared there wherever the executions link an action across a boundary. The file
 * keeps a manifest of the child renders and their hashes, the order, the ranges, the effects and the composer version.
 */
final class Video3DTimelineService
{
    /** @var string the format of the timeline this service reads */
    public const FORMAT = 'moto-3d-timeline-v1';

    /** @var string the format of the metadata kept beside a whole-timeline reference video */
    public const REFERENCE_FORMAT = 'moto-3d-timeline-reference-v1';

    /** @var string the format of the metadata kept beside a whole-timeline video made by compose() */
    public const FILM_FORMAT = 'moto-3d-timeline-film-v1';

    /** @var string the version of compose(): what a composed file is made by */
    public const COMPOSER = 'moto-3d-timeline-composer-v2';

    /** @var string the format of the pinned input of the sequence capture page */
    public const SEQUENCE_INPUT_FORMAT = 'moto-3d-sequence-input-v1';

    /** @var string compose() joined the files of the shots, no frame rendered again */
    public const METHOD_STREAM_COPY = 'stream_copy';

    /** @var string compose() rendered every frame of the whole timeline again and encoded it */
    public const METHOD_SEQUENCE = 'sequence_render';

    /** @var int the code of the exception compose() throws when a pinned record or a source changed: the run is stale */
    public const STALE = 409;

    /** @var int the code of the exception compose() throws when what it is given is not the timeline: wrong order, a render of another plan, a shot without a finished export */
    public const INVALID = 422;

    /** @var int the code of the exception compose() throws when a tool, the executor, FFmpeg or the file check fails */
    public const FAILED = 500;

    /** @var string the name the screen gives the whole-timeline reference video */
    public const LABEL = 'Video tham chiếu chuyển động toàn timeline';

    private const DIRECTORY = 'timeline';

    private const VIDEO = 'timeline_reference.mp4';

    private const MANIFEST = 'timeline_reference.json';

    private const SEQUENCE_INPUT = 'sequence_input.json';

    /** @var list<string> the failures of the sequence executor that are checks of the content, not of the machine */
    private const CHECK_FAILURES = ['execution_check_failed', 'execution_runtime_unsupported', 'plan_invalid', 'plan_check_failed'];

    public function __construct(
        private readonly Video3DShotPlanRepositoryInterface $plans,
        private readonly Video3DModelRepositoryInterface $models,
        private readonly Moto3DShotSource $shots,
        private readonly Video3DRenderService $renders,
        private readonly MotoFilmPlanService $films,
        private readonly ClipConcatenator $concatenator,
        private readonly FilesystemFactory $storage,
        private readonly VideoRenderRepositoryInterface $renderRows,
        private readonly Moto3DExportRunner $runner,
        private readonly VideoRenderExecutionService $media,
    ) {}

    /**
     * The timeline as the screen shows it, on the approved shot plan as its run stored it (Moto3DShotSource::stored()). The preview,
     * the whole film and the join read the approved sources in full themselves.
     *
     * @return array<string, mixed> what the block "Xem trước toàn timeline 3D" shows: supported, error, format, source {stage_id, revision, content_hash},
     *                              total_ms, plan_total_ms, ready, missing list<{shot_id, code, message}>, problems list<{code, subject, message}>,
     *                              shots list<{order, shot_id, scene_id, purpose (verbatim from the approved shot plan, null when it gives none), offset_ms, tl_in_ms, tl_out_ms, render_duration_ms, used_start_ms, used_duration_ms,
     *                              transition_in ?{kind, effect, each_side_ms, colour, problem, opens_moving? (true when the source opens the shot in the same set on the vehicle still moving on: Moto3DFilmShotSource::opensMoving())}, plan ?{id, revision, sha256, status, duration_ms, fps, approved_at},
     *                              latest_status (the status of the newest plan of a shot with no plan in use, else null), warnings (how many reference warnings the plan in use, else that newest plan, was accepted with: Video3DShotService::referenceWarnings()),
     *                              ready, reason ?{code, message}, model ?{id, revision, sha256, status}, export ?{render_id, path, sha256, bytes, duration_ms, frames, fps, width, height, created_at},
     *                              finished (the render ids of every finished export of the plan in use, newest first), job ?{render_id, status, message} (an export of it asked after the newest finished one, waiting, running or failed)}>,
     *                              transitions {allowed, dip ?{each_side_ms, colour}, problem}, continuity list<boundary>, reference {ready, reasons, key, files}
     */
    public function timeline(string $projectId): array
    {
        return array_diff_key($this->read($projectId, true), ['documents' => true, 'executions' => true, 'manifests' => true, 'records' => true]);
    }

    /**
     * @return array{mode: string, format: string, total_ms: int, models: array<string, array<string, mixed>>, entries: list<array{shot_id: string, scene_id: ?string, plan: array<string, mixed>, execution: mixed, model_id: string, start_ms: int, duration_ms: int, transition_in: ?array{kind: ?string, effect: string, each_side_ms: ?int, colour: ?string}, problems: list<array{document: string, code: string, path: string, message: string}>}>, continuity: list<array<string, mixed>>, catalog: array<string, mixed>, catalog_sha256: string, props?: array<string, mixed>, props_sha256?: string, tolerances?: array<string, mixed>, tolerances_sha256?: string} what the preview of the whole timeline loads: every shot with the document of its approved plan, the execution stored with that plan (typed by its schema, Moto3DStructure::execution(); null for a plan made before executions) and what the gate before a preview or an export finds in that plan and its model (Video3DTaskSupport, empty when they pass), the manifest of every 3D model those plans pin, the continuity differences, and the environment catalogue the sets are built from with its hash; when a shot has an execution, the prop catalogue and the tolerances the runtime reads it with, with their hashes. The documents are PHP arrays; the JSON answer writes them out through Moto3DStructure::runtime()
     *
     * @throws RuntimeException in Vietnamese when the timeline is not ready: the shots that lack an approved plan are named
     */
    public function preview(string $projectId): array
    {
        $timeline = $this->read($projectId);

        if (! $timeline['supported']) {
            throw new RuntimeException((string) $timeline['error']);
        }

        if (! $timeline['ready']) {
            throw new RuntimeException('Chưa xem trước được toàn timeline: '.implode(' ', array_column([...$timeline['missing'], ...$timeline['problems']], 'message')));
        }

        $models = array_map(static fn (array $manifest): array => Video3DTaskSupport::modelProblems($manifest), $timeline['manifests']);
        $executions = array_map(static fn (mixed $document): mixed => $document === null ? null : Moto3DStructure::execution($document), $timeline['executions']);

        return [
            'mode' => 'timeline',
            'format' => self::FORMAT,
            'total_ms' => (int) $timeline['total_ms'],
            'models' => $timeline['manifests'],
            'entries' => array_map(static fn (array $shot): array => [
                'shot_id' => $shot['shot_id'],
                'scene_id' => $shot['scene_id'],
                'plan' => $timeline['documents'][$shot['shot_id']],
                'catalog' => Moto3DEnvironmentCatalog::forEnvironment($timeline['documents'][$shot['shot_id']]['environment'] ?? []),
                'catalog_sha256' => $timeline['documents'][$shot['shot_id']]['environment']['catalog_sha256'] ?? Moto3DEnvironmentCatalog::sha256(),
                'execution' => $executions[$shot['shot_id']] ?? null,
                'assets' => Moto3DAssetCatalog::pins(Video3DRenderService::ASSET_SET, $timeline['documents'][$shot['shot_id']], $timeline['executions'][$shot['shot_id']] ?? null),
                'model_id' => (string) $shot['model']['id'],
                'start_ms' => (int) $shot['used_start_ms'],
                'duration_ms' => (int) $shot['used_duration_ms'],
                'transition_in' => $shot['transition_in'] === null ? null : array_diff_key($shot['transition_in'], ['problem' => true]),
                'problems' => [...$models[(string) $shot['model']['id']], ...Video3DTaskSupport::planProblems($timeline['documents'][$shot['shot_id']], $timeline['manifests'][(string) $shot['model']['id']])],
            ] + Video3DTaskSupport::renderPolicyInput($timeline['records'][$shot['shot_id']][0]->validation_json['execution'] ?? null), $timeline['shots']),
            'continuity' => $timeline['continuity'],
            'catalog' => Moto3DEnvironmentCatalog::document(),
            'catalog_sha256' => Moto3DEnvironmentCatalog::sha256(),
        ] + (array_filter($executions, static fn (mixed $document): bool => $document !== null) === [] ? [] : self::libraries(self::propsRelease(array_values(array_filter($executions, 'is_array'))), self::behaviorsRelease(array_values(array_filter($executions, 'is_array'))), self::tolerancesRelease(array_values(array_filter($executions, 'is_array')))));
    }

    /**
     * @param  list<array<string, mixed>>  $executions  the executions of the timeline
     * @return ?string the behavior release every execution pins, else the film release, which holds every entry of 1.0.0 unchanged; null for 1.0.0
     */
    private static function behaviorsRelease(array $executions): ?string
    {
        $pins = array_values(array_unique(array_map(static fn (array $execution): string => (string) Moto3DBehaviorCatalog::pinOf($execution), $executions)));

        return count($pins) === 1 ? ($pins[0] === '' ? null : $pins[0]) : Moto3DBehaviorCatalog::filmSha256();
    }

    /**
     * @param  list<array<string, mixed>>  $executions  the executions of the timeline
     * @return ?string the prop catalogue release every execution pins, else the newest release, which holds every entry of the others unchanged; null for the current release
     */
    private static function propsRelease(array $executions): ?string
    {
        $pins = array_values(array_unique(array_map(static fn (array $execution): string => (string) Moto3DPropCatalog::pinOf($execution), $executions)));

        return count($pins) === 1 ? ($pins[0] === '' ? null : $pins[0]) : Moto3DPropCatalog::filmSha256();
    }

    /**
     * @param  list<array<string, mixed>>  $executions  the executions of the timeline
     * @return ?string the tolerance release every execution pins, else the film release, which holds every entry of 1.0.0 unchanged; null for 1.0.0
     */
    private static function tolerancesRelease(array $executions): ?string
    {
        $pins = array_values(array_unique(array_map(static fn (array $execution): string => (string) Moto3DTolerances::pinOf($execution), $executions)));

        return count($pins) === 1 ? ($pins[0] === '' ? null : $pins[0]) : Moto3DTolerances::filmSha256();
    }

    /**
     * @param  ?string  $props  the release of the prop catalogue, null for the current one
     * @param  ?string  $behaviors  the release of the behavior library, null for 1.0.0
     * @param  ?string  $tolerances  the release of the tolerances, null for 1.0.0
     * @return array{props: \stdClass, props_sha256: string, tolerances: \stdClass, tolerances_sha256: string, behaviors: \stdClass, behaviors_sha256: string} the prop catalogue, the tolerances and the behavior library as released, decoded as objects (Moto3DStructure::runtime() does not type them, so an empty object of theirs stays {}), with their hashes
     */
    private static function libraries(?string $props, ?string $behaviors = null, ?string $tolerances = null): array
    {
        return [
            'props' => Moto3DPropCatalog::runtime($props),
            'props_sha256' => Moto3DPropCatalog::sha256($props),
            'tolerances' => json_decode(Moto3DTolerances::json($tolerances), false, 512, JSON_THROW_ON_ERROR),
            'tolerances_sha256' => Moto3DTolerances::sha256($tolerances),
            'behaviors' => Moto3DBehaviorCatalog::runtime($behaviors),
            'behaviors_sha256' => Moto3DBehaviorCatalog::sha256($behaviors),
        ];
    }

    /**
     * Makes the whole-timeline video of a run from one finished export of every shot, in the order of the timeline. Every
     * export is held to the timeline now: a succeeded motion reference of that shot, pinning the approved plan in use and its
     * model (and the execution stored with that plan, by hash), with its file on disk at the hash it recorded; and the
     * approved sources of every shot are read again in one read (Video3DRenderService::changedSources(), the strict check).
     * When every transition is a cut and every shot is used whole, the files are joined by stream copy; otherwise every frame
     * of the timeline is rendered again on the sequence capture page from the documents the exports pinned — frame n of the
     * film at n × 1000 / fps ms shows the located shot at its own local time inside its used range, a dip as its colour over
     * each side — encoded with the preset, and the continuity of the used ranges is compared where the executions link an
     * action across a boundary. Either way the file is checked (ffprobe and a full decode: frames, 1080×1920, fps, codec,
     * pixel format, no audio) and kept with its manifest; the same exports, ranges, effects, composer and renderer give the
     * same file, made once. Nothing is retimed, looped, dropped or cut where the film policy does not cut.
     *
     * @param  list<array{shot_id: string, render_id: string}>  $shotRenders  one finished export per shot, in timeline order
     * @param  array{on_tick?: callable(): bool, on_event?: callable(array<string, mixed>): bool, base_url?: ?string}  $options  on_tick: asked about every 200 ms while a render or an encode runs (renew a lease, see a cancel), false stops it; on_event: every progress event of the sequence executor (stage, frame n of N), false stops it; base_url: scheme and host the executor opens the capture page on (video.moto3d.capture_base_url otherwise)
     * @return array{ok: bool, file: ?array<string, mixed>, manifest: ?array<string, mixed>, problems: list<array<string, mixed>>, reused: bool} ok with the file as references() lists it plus its path, and its manifest; not ok (no file) when the checks of the sequence fail: problems lists every error (CONTRACT §4, continuity mismatches included) with the shot, step, actor, events and time
     *
     * @throws RuntimeException in Vietnamese, with code STALE when a plan, a model, an execution or a source pinned by the exports changed; INVALID when the given exports are not one finished export per shot of the ready timeline in its order; FAILED when this machine cannot render or join, the executor or FFmpeg fails, it was stopped, or the file does not pass its check. Nothing is left behind
     */
    public function compose(string $projectId, array $shotRenders, ?string $requesterId = null, array $options = []): array
    {
        $timeline = $this->read($projectId);

        if (! $timeline['supported']) {
            throw new RuntimeException((string) $timeline['error'], self::INVALID);
        }

        $stale = array_values(array_filter($timeline['missing'], static fn (array $row): bool => $row['code'] === 'stale'));

        if ($stale !== []) {
            throw new RuntimeException('Chưa dựng được '.self::LABEL.': '.count($stale).' shot có kế hoạch 3D cần cập nhật vì nguồn đã đổi — '.implode(' ', array_column($stale, 'message')), self::STALE);
        }

        if (! $timeline['ready']) {
            throw new RuntimeException('Chưa dựng được '.self::LABEL.': '.implode(' ', array_column([...$timeline['missing'], ...$timeline['problems']], 'message')), self::INVALID);
        }

        $children = $this->children($projectId, $timeline, $shotRenders);
        $changed = $this->renders->changedSources($projectId, array_map(static fn (array $shot): array => $timeline['records'][$shot['shot_id']], $timeline['shots']));

        if ($changed !== []) {
            throw new RuntimeException('Chưa dựng được '.self::LABEL.': nguồn đã duyệt của '.count($changed).' shot đã đổi sau khi lập kế hoạch 3D ('.implode(', ', array_column($changed, 'shot_id')).') — '.implode(' ', array_values(array_unique(array_column($changed, 'message')))), self::STALE);
        }

        $disk = $this->storage->disk((string) config('video.moto3d.disk'));

        if (! $disk instanceof FilesystemAdapter || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new RuntimeException('Đĩa lưu video 3D không phải đĩa cục bộ — chưa dựng được '.self::LABEL.' trên máy này.', self::FAILED);
        }

        $tolerance = (int) self::presetOf($timeline)['duration_tolerance_ms'];
        $whole = true;

        foreach ($timeline['shots'] as $index => $shot) {
            $artifact = $children[$index]['artifact'];
            $whole = $whole && ($index === 0 || ($shot['transition_in']['effect'] ?? null) === 'straight') && $shot['used_start_ms'] === 0 && abs((int) $artifact['duration_ms'] - (int) $shot['used_duration_ms']) <= $tolerance;
        }

        $method = $whole ? self::METHOD_STREAM_COPY : self::METHOD_SEQUENCE;
        $verifySeek = $method === self::METHOD_SEQUENCE ? Video3DRenderService::verifySeekMode() : null;
        $key = self::filmKey($projectId, $timeline, $children, $method, $verifySeek);
        $stored = $this->stored($projectId, $key, $key);

        if ($stored !== null) {
            return ['ok' => true, 'file' => $stored + $this->videoPath($projectId, $key), 'manifest' => $this->manifestOf($projectId, $key), 'problems' => [], 'reused' => true];
        }

        if ($method === self::METHOD_SEQUENCE && ($tools = $this->runner->problem()) !== null) {
            throw new RuntimeException('Máy này chưa dựng được '.self::LABEL.': '.$tools.' — chưa có gì được tạo.', self::FAILED);
        }

        $directory = $this->directory($projectId).DIRECTORY_SEPARATOR.$key;
        File::ensureDirectoryExists($directory);
        $work = $directory.DIRECTORY_SEPARATOR.'work-'.Str::uuid();
        File::ensureDirectoryExists($work);

        try {
            $made = $method === self::METHOD_STREAM_COPY
                ? $this->joinFiles($children, $work, self::presetOf($timeline))
                : $this->renderSequence($projectId, $key, $timeline, $children, $work, $options, $verifySeek);

            if (! $made['ok']) {
                return ['ok' => false, 'file' => null, 'manifest' => null, 'problems' => $made['problems'], 'reused' => false];
            }

            $manifest = $this->filmManifest($projectId, $key, $method, $timeline, $children, $made, $requesterId);
            $video = $directory.DIRECTORY_SEPARATOR.self::VIDEO;

            if (is_file($video) && ($again = $this->stored($projectId, $key, $key)) !== null) {
                return ['ok' => true, 'file' => $again + $this->videoPath($projectId, $key), 'manifest' => $this->manifestOf($projectId, $key), 'problems' => [], 'reused' => true];
            }

            @unlink($video);

            if (! @rename($made['mp4'], $video)) {
                throw new RuntimeException('Không lưu được '.self::LABEL.' vào thư mục 3D của dự án.', self::FAILED);
            }

            $seekProblem = self::keepSeekCheck($work, $directory, is_array($made['seek_check'] ?? null) ? $made['seek_check'] : []);

            if ($seekProblem !== null) {
                @unlink($video);

                throw new RuntimeException($seekProblem, self::FAILED);
            }

            File::put($directory.DIRECTORY_SEPARATOR.self::MANIFEST, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return ['ok' => true, 'file' => self::describe($manifest, $key) + $this->videoPath($projectId, $key), 'manifest' => $manifest, 'problems' => [], 'reused' => false];
        } finally {
            $this->removeWork($work);

            if (! is_file($directory.DIRECTORY_SEPARATOR.self::MANIFEST)) {
                @unlink($directory.DIRECTORY_SEPARATOR.self::SEQUENCE_INPUT);
                @rmdir($directory);
            }
        }
    }

    /**
     * The pinned input of the sequence capture page of one composition: the documents of every shot as its export froze them
     * (decoded as objects, so an empty object stays {} and an empty list []), the used ranges, the transitions, the preset,
     * the frames expected, and the environment catalogue, the prop catalogue and the tolerances the exports pinned — each
     * held to its hash.
     *
     * @return array<string, mixed> what the capture page writes out through Moto3DStructure::runtime()
     *
     * @throws RuntimeException when the 3D module is off, the key has no pinned input of the project, or a catalogue it pinned is no longer the released one
     */
    public function sequenceInput(string $projectId, string $key): array
    {
        if (($off = $this->renders->unavailable()) !== null) {
            throw new RuntimeException($off);
        }

        $file = $this->directory($projectId).DIRECTORY_SEPARATOR.$key.DIRECTORY_SEPARATOR.self::SEQUENCE_INPUT;
        $document = preg_match('/^[a-f0-9]{64}$/', $key) === 1 && is_file($file) ? json_decode((string) file_get_contents($file), false) : null;

        if (! $document instanceof stdClass || ($document->format ?? null) !== self::SEQUENCE_INPUT_FORMAT || ($document->project_id ?? null) !== $projectId || ($document->key ?? null) !== $key) {
            throw new RuntimeException('Không có đầu vào dựng toàn timeline với mã này.');
        }

        if (! Moto3DEnvironmentCatalog::knows($document->catalog_sha256 ?? null)) {
            throw new RuntimeException('Thư viện bối cảnh 3D đã đổi từ lúc ghim đầu vào dựng toàn timeline.');
        }

        $input = (array) $document;
        $input['preset'] = (array) $document->preset;
        $input['catalog'] = Moto3DEnvironmentCatalog::released($document->catalog_sha256)['document'];
        foreach ($input['shots'] as $shot) {
            $hash = $shot->catalog_sha256 ?? $document->catalog_sha256;
            if (! Moto3DEnvironmentCatalog::knows($hash) || $hash !== ($shot->plan->environment->catalog_sha256 ?? $document->catalog_sha256)) {
                throw new RuntimeException('Thư viện bối cảnh 3D của shot '.($shot->shot_id ?? '').' không khớp bản đã ghim.');
            }
            $shot->catalog_sha256 = $hash;
            $shot->catalog = Moto3DEnvironmentCatalog::runtime($hash);
        }
        $libraries = null;

        foreach (['props' => 'Thư viện đạo cụ', 'tolerances' => 'Bộ dung sai', 'behaviors' => 'Thư viện động tác'] as $name => $label) {
            $pinned = $document->{$name.'_sha256'} ?? null;

            if ($pinned === null) {
                continue;
            }

            $libraries ??= self::libraries(Moto3DPropCatalog::knows($document->props_sha256 ?? null) ? (string) $document->props_sha256 : null, is_string($document->behaviors_sha256 ?? null) && Moto3DBehaviorCatalog::known('sha256:'.self::bare($document->behaviors_sha256)) ? 'sha256:'.self::bare($document->behaviors_sha256) : null, is_string($document->tolerances_sha256 ?? null) && Moto3DTolerances::known((string) $document->tolerances_sha256) ? 'sha256:'.self::bare($document->tolerances_sha256) : null);

            if (self::bare($libraries[$name.'_sha256']) !== self::bare($pinned)) {
                throw new RuntimeException($label.' 3D đã đổi từ lúc ghim đầu vào dựng toàn timeline.');
            }

            $input[$name] = $libraries[$name];
        }

        return $input;
    }

    /**
     * @return string the temporary signed URL of the sequence capture page of one composition, valid for its whole render
     */
    public function sequenceCaptureUrl(string $projectId, string $key, int $seconds, ?string $baseUrl = null): string
    {
        return rtrim($baseUrl ?? (string) config('video.moto3d.capture_base_url'), '/').URL::temporarySignedRoute('video-projects.3d-capture-sequence', now()->addSeconds($seconds + (int) config('video.moto3d.timeouts.load_seconds') + 300), ['id' => $projectId, 'key' => $key], false);
    }

    /**
     * Holds every given export to the ready timeline: one per shot in timeline order, a succeeded motion reference of that
     * shot in the project that pins the plan in use and its model by id and hash and the execution of that plan by hash, with
     * its file on disk at the hash it recorded.
     *
     * @param  array<string, mixed>  $timeline  read()
     * @param  list<mixed>  $shotRenders
     * @return list<array{shot_id: string, render_id: string, artifact: array<string, mixed>, file: string, frozen: \stdClass, execution_sha256: ?string}> by timeline order: the video artifact the export recorded, its absolute file, the request it froze decoded as objects and the bare hash of the execution it pinned
     *
     * @throws RuntimeException with code INVALID or STALE, in Vietnamese, naming the shot
     */
    private function children(string $projectId, array $timeline, array $shotRenders): array
    {
        $expected = array_column($timeline['shots'], 'shot_id');
        $given = array_map(static fn (mixed $row): string => is_array($row) && is_string($row['shot_id'] ?? null) ? $row['shot_id'] : '?', array_values($shotRenders));

        if ($given !== $expected) {
            throw new RuntimeException('Chưa dựng được '.self::LABEL.': cần đúng một lượt xuất cho mỗi shot theo thứ tự timeline ('.implode(', ', $expected).'), được giao '.($given === [] ? 'không shot nào' : implode(', ', $given)).'.', self::INVALID);
        }

        $videos = $this->storage->disk((string) config('video.veo.disk'));
        $children = [];

        foreach (array_values($shotRenders) as $index => $row) {
            $shot = $timeline['shots'][$index];
            $shotId = (string) $shot['shot_id'];
            $renderId = (string) ($row['render_id'] ?? '');
            $render = Str::isUuid($renderId) ? $this->renderRows->findMotionReference($renderId) : null;
            $json = $render === null ? '' : (string) $render->render_request_json;
            $spec = json_decode($json, true);
            $refuse = static fn (int $code, string $message): RuntimeException => new RuntimeException('Chưa dựng được '.self::LABEL.': '.$shotId.' — '.$message, $code);
            $named = 'lượt xuất '.substr($renderId, 0, 8);

            if ($render === null || $render->provider !== Video3DRenderService::PROVIDER || ! is_array($spec) || ($spec['kind'] ?? null) !== Video3DRenderService::KIND || ($spec['project_id'] ?? null) !== $projectId || ($spec['shot']['id'] ?? null) !== $shotId) {
                throw $refuse(self::INVALID, $named.' không phải lượt xuất Video tham chiếu chuyển động của shot này trong dự án.');
            }

            if ($render->execution_status !== RenderStatus::SUCCEEDED) {
                throw $refuse(self::INVALID, $named.' chưa xuất xong (trạng thái '.$render->execution_status->value.').');
            }

            if (($spec['plan']['id'] ?? null) !== $shot['plan']['id'] || ($spec['plan']['sha256'] ?? null) !== $shot['plan']['sha256'] || ($spec['model']['id'] ?? null) !== $shot['model']['id'] || ($spec['model']['sha256'] ?? null) !== $shot['model']['sha256']) {
                throw $refuse(self::STALE, $named.' ghim kế hoạch 3D bản '.json_encode($spec['plan']['revision'] ?? null).' / mô hình 3D bản '.json_encode($spec['model']['revision'] ?? null).', không phải bản đang dùng (kế hoạch bản '.$shot['plan']['revision'].', mô hình bản '.$shot['model']['revision'].') — xuất lại shot này.');
            }

            $pinned = self::bare($spec['execution']['sha256'] ?? null);

            if ($pinned !== self::bare($shot['plan']['execution_sha256'] ?? null)) {
                throw $refuse(self::STALE, $named.' ghim execution '.json_encode($pinned).', kế hoạch 3D đang dùng có execution '.json_encode(self::bare($shot['plan']['execution_sha256'] ?? null)).' — xuất lại shot này.');
            }

            $artifact = (array) ($render->artifact_manifest['artifacts'][0] ?? []);
            $path = (string) ($artifact['path'] ?? '');

            if ($path === '' || ! $videos->exists($path)) {
                throw $refuse(self::INVALID, 'file video của '.$named.' không còn trên đĩa — xuất lại shot này.');
            }

            $file = $videos->path($path);

            if (! hash_equals((string) ($artifact['sha256'] ?? ''), (string) hash_file('sha256', $file))) {
                throw $refuse(self::INVALID, 'file video của '.$named.' đã khác bản lượt xuất ghi (sha256 lệch) — xuất lại shot này.');
            }

            $children[] = ['shot_id' => $shotId, 'render_id' => $renderId, 'artifact' => $artifact, 'file' => $file, 'frozen' => json_decode($json, false), 'execution_sha256' => $pinned, 'seek_check' => is_array($render->artifact_manifest['seek_check'] ?? null) ? $render->artifact_manifest['seek_check'] : ['status' => 'not_checked', 'mode' => null]];
        }

        return $children;
    }

    /**
     * @param  array<string, mixed>  $timeline  read()
     * @param  list<array<string, mixed>>  $children  children()
     * @param  ?string  $verifySeek  the seek check a render of the frames pins (Video3DRenderService::verifySeekMode()), null for a stream copy or none
     * @return string the key of a composition: the composer, the method, the approved shot plan, every child export with the hash of its file, every used range and transition, and — for a render of the frames — the renderer, the preset, the environment catalogue and the seek check, so a stored film made under another check is never served for this one
     */
    private static function filmKey(string $projectId, array $timeline, array $children, string $method, ?string $verifySeek): string
    {
        $rows = [];

        foreach ($timeline['shots'] as $index => $shot) {
            $in = $index === 0 ? null : $shot['transition_in'];
            $rows[] = [$shot['shot_id'], $children[$index]['render_id'], (string) $children[$index]['artifact']['sha256'], $shot['used_start_ms'], $shot['used_duration_ms'], $in === null ? null : [$in['effect'], $in['each_side_ms'], $in['colour']]];
        }

        $engine = $method === self::METHOD_SEQUENCE ? [Video3DRenderService::rendererVersion()['sha256'], (string) self::presetOf($timeline)['id'], Moto3DEnvironmentCatalog::sha256(), $verifySeek] : null;

        return hash('sha256', (string) json_encode([self::FILM_FORMAT, self::COMPOSER, $method, $projectId, $timeline['source']['stage_id'] ?? null, $timeline['source']['content_hash'] ?? null, $rows, $engine]));
    }

    /**
     * The stream copy of the files of the shots, in order (one shot: its file as it is), checked against the frames the
     * exports recorded.
     *
     * @param  list<array<string, mixed>>  $children
     * @param  array<string, mixed>  $preset  presetOf() of the timeline
     * @return array{ok: true, problems: list<array<string, mixed>>, mp4: string, frames: int, check: array<string, mixed>, report: null}
     *
     * @throws RuntimeException with code FAILED when FFmpeg refuses or the file fails its check
     */
    private function joinFiles(array $children, string $work, array $preset): array
    {
        $mp4 = $work.DIRECTORY_SEPARATOR.'timeline.mp4';
        $files = array_column($children, 'file');
        $frames = array_sum(array_map(static fn (array $child): int => (int) ($child['artifact']['frames'] ?? 0), $children));

        if (count($files) === 1) {
            if (! @copy($files[0], $mp4)) {
                throw new RuntimeException('Không chép được video của '.$children[0]['shot_id'].' làm '.self::LABEL.'.', self::FAILED);
            }
        } else {
            $result = $this->concatenator->concat($files, $mp4);

            if (! $result->successful) {
                throw new RuntimeException('FFmpeg không ghép được '.count($files).' video ('.$result->code.'): '.implode('; ', $result->reasons).' — chưa có file nào được tạo.', self::FAILED);
            }
        }

        return ['ok' => true, 'problems' => [], 'mp4' => $mp4, 'frames' => $frames, 'check' => $this->checkFile($mp4, $frames, $preset), 'report' => null];
    }

    /**
     * Renders every frame of the whole timeline again on the sequence capture page from the documents the exports pinned,
     * encodes them with the preset and checks the file.
     *
     * @param  array<string, mixed>  $timeline  read()
     * @param  list<array<string, mixed>>  $children
     * @param  array{on_tick?: callable(): bool, on_event?: callable(array<string, mixed>): bool, base_url?: ?string}  $options
     * @param  ?string  $verifySeek  the seek check compose() pinned in the key of this composition
     * @return array{ok: bool, problems: list<array<string, mixed>>, mp4?: string, frames?: int, check?: array<string, mixed>, report?: array<string, mixed>, seek_check?: array<string, mixed>} not ok, with every error of the failing check layers, when the page refused the sequence on its checks; seek_check is Moto3DExportRunner::seekCheck() of the run, with the name, sha256 and size of seek-check.json once it passed
     *
     * @throws RuntimeException with code INVALID when the timeline has no frame or another rate, FAILED when the executor, FFmpeg or the file check fails or the run was stopped
     */
    private function renderSequence(string $projectId, string $key, array $timeline, array $children, string $work, array $options, ?string $verifySeek): array
    {
        $preset = self::presetOf($timeline);
        $fps = (int) $preset['fps'];
        $total = (int) $timeline['total_ms'];
        $frames = intdiv($total * $fps, 1000);

        foreach ($timeline['shots'] as $shot) {
            if (($shot['plan']['fps'] ?? null) !== $fps) {
                throw new RuntimeException('Chưa dựng được '.self::LABEL.': kế hoạch 3D của '.$shot['shot_id'].' ở '.json_encode($shot['plan']['fps'] ?? null).' fps, bộ xuất ở '.$fps.' fps.', self::INVALID);
            }
        }

        if ($frames < 1) {
            throw new RuntimeException('Chưa dựng được '.self::LABEL.': timeline dài '.$total.' ms không có khung nào.', self::INVALID);
        }

        self::assertAssets($children);
        $this->writeSequenceInput($projectId, $key, $timeline, $children, $frames);
        $tick =is_callable($options['on_tick'] ?? null) ? $options['on_tick'] : static fn (): bool => true;
        $event = is_callable($options['on_event'] ?? null) ? $options['on_event'] : static fn (array $event): bool => true;
        $shots = max(1, (int) ceil($total / max(1, (int) config('video.moto3d.max_duration_ms'))));
        $seconds = (int) config('video.moto3d.timeouts.total_seconds') * $shots;
        $capture = $this->runner->capture([
            'mode' => 'sequence',
            'url' => $this->sequenceCaptureUrl($projectId, $key, $seconds, isset($options['base_url']) && is_string($options['base_url']) ? $options['base_url'] : null),
            'out' => $work,
            'width' => (int) $preset['width'],
            'height' => (int) $preset['height'],
            'frames' => $frames,
            'total_seconds' => $seconds,
            'verify_seek' => $verifySeek,
        ], $event, $tick);

        if ($capture['stopped']) {
            throw new RuntimeException('Đã dừng dựng '.self::LABEL.' theo yêu cầu — không có file nào được dùng.', self::FAILED);
        }

        $seekCheck = Moto3DExportRunner::seekCheck($work, $verifySeek, $capture, $frames);
        $seekFile = $work.DIRECTORY_SEPARATOR.Moto3DExportRunner::SEEK_CHECK_FILE;

        if ($seekCheck['status'] === 'passed') {
            $seekCheck['file'] = ['name' => Moto3DExportRunner::SEEK_CHECK_FILE, 'sha256' => (string) hash_file('sha256', $seekFile), 'bytes' => (int) filesize($seekFile)];
        }
        $read = Moto3DExportRunner::report($work, $frames, (int) $preset['width'], (int) $preset['height']);

        if (! $capture['ok']) {
            $problems = in_array((string) $capture['code'], self::CHECK_FAILURES, true) && is_array($read['report']) ? self::failing($read['report']) : [];

            if ($problems !== []) {
                return ['ok' => false, 'problems' => $problems];
            }

            throw new RuntimeException('Bộ dựng 3D không dựng được '.self::LABEL.' ('.$capture['code'].'): '.$capture['message'], self::FAILED);
        }

        if ($read['problem'] !== null || $read['report'] === null || ($read['report']['format'] ?? null) !== Moto3DExportRunner::REPORT_FORMATS[1]) {
            throw new RuntimeException('Báo cáo kiểm của lượt dựng '.self::LABEL.' không đọc được: '.($read['problem'] ?? 'thiếu báo cáo toàn timeline').'.', self::FAILED);
        }

        if ($seekCheck['status'] === 'failed') {
            throw new RuntimeException('Kiểm tua của lượt dựng '.self::LABEL.' không trọn: '.($seekCheck['message'] ?? '').' — không ghép video.', self::FAILED);
        }

        for ($index = 0; $index < $frames; $index++) {
            if (! is_file($work.DIRECTORY_SEPARATOR.sprintf('frame_%06d.png', $index))) {
                throw new RuntimeException('Bộ dựng báo xong nhưng thiếu khung '.$index.'/'.$frames.' của '.self::LABEL.' — không ghép video.', self::FAILED);
            }
        }

        self::assertAssets($children);
        $mp4 = $work.DIRECTORY_SEPARATOR.'timeline.mp4';
        $encoded = $this->runner->encode($work, $frames, $preset, $mp4, (int) config('video.moto3d.timeouts.encode_seconds') * $shots, $tick);

        if ($encoded['stopped']) {
            throw new RuntimeException('Đã dừng dựng '.self::LABEL.' theo yêu cầu — không có file nào được dùng.', self::FAILED);
        }

        if (! $encoded['ok']) {
            throw new RuntimeException('FFmpeg không ghép được '.$frames.' khung của '.self::LABEL.' thành MP4: '.$encoded['message'], self::FAILED);
        }

        return ['ok' => true, 'problems' => [], 'mp4' => $mp4, 'frames' => $frames, 'check' => $this->checkFile($mp4, $frames, $preset), 'report' => $read['report'], 'seek_check' => $seekCheck];
    }

    /**
     * Holds the assets every export of the timeline pinned to the files on disk (Moto3DAssetCatalog::verify()), before the
     * sequence page renders them and again before its frames are encoded.
     *
     * @param  list<array<string, mixed>>  $children  children()
     *
     * @throws RuntimeException with code FAILED naming the shot and the asset that is missing or off its pin
     */
    private static function assertAssets(array $children): void
    {
        foreach ($children as $child) {
            if (! isset($child['frozen']->assets)) {
                continue;
            }

            $problems = Moto3DAssetCatalog::verify(json_decode((string) json_encode($child['frozen']->assets), true));

            if ($problems !== []) {
                throw new RuntimeException('Chưa dựng được '.self::LABEL.': tài nguyên 3D mà lượt xuất của '.$child['shot_id'].' ghim không còn như lúc ghim — '.Moto3DAssetCatalog::text($problems).' — không dựng thay bằng hình khối.', self::FAILED);
            }
        }
    }

    /**
     * Writes the pinned input of the sequence capture page beside the composition: every shot with the model, plan and
     * execution documents its export froze (decoded as objects), its used range and the transition into it, and the asset
     * pins and the people of the shot (framing, face visibility) when its export pinned them.
     *
     * @param  array<string, mixed>  $timeline  read()
     * @param  list<array<string, mixed>>  $children
     *
     * @throws RuntimeException with code INVALID when the exports pin different prop catalogues, tolerances or behaviour libraries
     */
    private function writeSequenceInput(string $projectId, string $key, array $timeline, array $children, int $frames): void
    {
        $preset = self::presetOf($timeline);
        $pins = ['props' => [], 'tolerances' => [], 'behaviors' => []];
        $shots = [];

        foreach ($timeline['shots'] as $index => $shot) {
            $frozen = $children[$index]['frozen'];
            $execution = $frozen->execution->document ?? null;

            if ($execution !== null) {
                foreach (array_keys($pins) as $name) {
                    $sha = $execution->pins->{$name}->sha256 ?? null;

                    if (is_string($sha)) {
                        $pins[$name][$sha] = true;
                    }
                }
            }

            $in = $index === 0 ? null : $shot['transition_in'];
            $shots[] = (object) ([
                'shot_id' => $shot['shot_id'],
                'render_id' => $children[$index]['render_id'],
                'model_id' => (string) $frozen->model->id,
                'model' => $frozen->model->document,
                'plan' => $frozen->plan->document,
                'catalog_sha256' => $frozen->plan->document->environment->catalog_sha256 ?? $frozen->catalog_sha256,
                'execution' => $execution,
                'used_start_ms' => (int) $shot['used_start_ms'],
                'used_duration_ms' => (int) $shot['used_duration_ms'],
                'transition_in' => $in === null ? null : ['kind' => $in['kind'], 'effect' => $in['effect'], 'each_side_ms' => $in['each_side_ms'], 'colour' => $in['colour']] + (($in['opens_moving'] ?? false) === true ? ['opens_moving' => true] : []),
            ] + (isset($frozen->assets) ? ['assets' => $frozen->assets] : []) + (isset($frozen->people) ? ['people' => $frozen->people] : [])
                + (isset($frozen->policy) ? ['policy' => $frozen->policy, 'policy_document' => $frozen->policy_document ?? null] : []));
        }

        foreach ($pins as $name => $values) {
            if (count($values) > 1) {
                throw new RuntimeException('Chưa dựng được '.self::LABEL.': các shot ghim '.count($values).' bản '.$name.' khác nhau ('.implode(', ', array_map(static fn (string $sha): string => substr((string) self::bare($sha), 0, 12), array_keys($values))).') — xuất lại các shot trên cùng một bản.', self::INVALID);
            }
        }

        $document = [
            'format' => self::SEQUENCE_INPUT_FORMAT,
            'mode' => 'sequence',
            'key' => $key,
            'project_id' => $projectId,
            'composer' => self::COMPOSER,
            'source' => $timeline['source'],
            'preset' => ['id' => (string) $preset['id'], 'width' => (int) $preset['width'], 'height' => (int) $preset['height'], 'fps' => (int) $preset['fps'], 'duration_ms' => (int) $timeline['total_ms'], 'frames' => $frames],
            'expected_frames' => $frames,
            'catalog_sha256' => Moto3DEnvironmentCatalog::sha256(),
            'props_sha256' => array_key_first($pins['props']),
            'tolerances_sha256' => array_key_first($pins['tolerances']),
            'behaviors_sha256' => array_key_first($pins['behaviors']),
            'shots' => $shots,
        ];
        $file = $this->directory($projectId).DIRECTORY_SEPARATOR.$key.DIRECTORY_SEPARATOR.self::SEQUENCE_INPUT;
        $temporary = $file.'.tmp-'.Str::uuid();
        File::put($temporary, Moto3DStructure::encode($document));

        if (! @rename($temporary, $file)) {
            @unlink($temporary);

            throw new RuntimeException('Không ghi được đầu vào dựng '.self::LABEL.'.', self::FAILED);
        }
    }

    /**
     * @param  array<string, mixed>  $timeline  read()
     * @return array<string, mixed> the render preset of the rate the timeline is made at (Video3DTaskSupport::preset()): the rate the 3D plan of its first shot exports at, which renderSequence() holds every other shot to; the preset of config for a timeline whose first shot has no plan
     */
    private static function presetOf(array $timeline): array
    {
        return Video3DTaskSupport::preset((int) ($timeline['shots'][0]['plan']['fps'] ?? Moto3DShotDraft::FPS));
    }

    /**
     * Checks a whole-timeline file like the file of a shot export (ffprobe and a full decode): exactly the frames, the size,
     * the rate, the codec, the pixel format and the pixel shape of the preset, a length of frames × 1000 / fps ms, no sound.
     *
     * @param  array<string, mixed>  $preset  presetOf() of the timeline
     * @return array<string, mixed> the media check (VideoRenderExecutionService::checkClipFile())
     *
     * @throws RuntimeException with code FAILED when it does not pass
     */
    private function checkFile(string $mp4, int $frames, array $preset): array
    {
        $fps = (int) $preset['fps'];
        $fileMs = intdiv($frames * 1000, $fps);
        $policy = [
            'version' => 'moto3d-timeline-media-v1',
            'duration_ms' => $fileMs,
            'duration_tolerance_ms' => (int) $preset['duration_tolerance_ms'],
            'output_size' => [(int) $preset['width'], (int) $preset['height']],
            'used_start_ms' => 0,
            'used_end_ms' => $fileMs,
            'audio' => MotoContract::AUDIO_ALLOW_SILENT,
            'av_drift_ms' => null,
            'fps' => $fps,
            'frames' => $frames,
            'codec' => (string) $preset['codec'],
            'pixel_format' => (string) $preset['pix_fmt'],
            'sar' => (string) $preset['sar'],
        ];
        $check = $this->media->checkClipFile($mp4, $policy, ['path' => basename($mp4), 'sha256' => (string) hash_file('sha256', $mp4), 'bytes' => (int) filesize($mp4), 'mime' => 'video/mp4']);

        if (! $check['passed'] || (int) ($check['measured']['audio_streams'] ?? 0) !== 0) {
            throw new RuntimeException('File '.self::LABEL.' không đạt kiểm tra: '.($check['reason'] ?? 'file có luồng tiếng, video tham chiếu không có âm thanh').'.', self::FAILED);
        }

        return $check;
    }

    /**
     * @param  array<string, mixed>  $timeline  read()
     * @param  list<array<string, mixed>>  $children
     * @param  array<string, mixed>  $made  joinFiles() or renderSequence()
     * @return array<string, mixed> the manifest of a composition: the composer and method, the approved shot plan, every child export (render id, hash of its file, frames) with its order, offset, used range, transition, plan, model and execution pins, the renderer of a render of the frames, the sequence report with its file layer filled, and the file as ffprobe measured it
     */
    private function filmManifest(string $projectId, string $key, string $method, array $timeline, array $children, array $made, ?string $requesterId): array
    {
        $preset = self::presetOf($timeline);
        $fps = (int) $preset['fps'];
        $measured = (array) $made['check']['measured'];
        $mp4 = (string) $made['mp4'];
        $parts = [];

        foreach ($timeline['shots'] as $index => $shot) {
            $parts[] = [
                'order' => $index + 1,
                'shot_id' => $shot['shot_id'],
                'render_id' => $children[$index]['render_id'],
                'sha256' => (string) $children[$index]['artifact']['sha256'],
                'frames' => (int) ($children[$index]['artifact']['frames'] ?? 0),
                'offset_ms' => (int) $shot['offset_ms'],
                'used_start_ms' => (int) $shot['used_start_ms'],
                'used_duration_ms' => (int) $shot['used_duration_ms'],
                'transition_in' => $index === 0 || $shot['transition_in'] === null ? null : array_diff_key($shot['transition_in'], ['problem' => true]),
                'plan' => array_intersect_key((array) $shot['plan'], array_flip(['id', 'revision', 'sha256'])),
                'model' => array_intersect_key((array) $shot['model'], array_flip(['id', 'revision', 'sha256'])),
                'execution_sha256' => $children[$index]['execution_sha256'],
            ];
        }

        $file = [
            'name' => self::VIDEO,
            'sha256' => (string) hash_file('sha256', $mp4),
            'bytes' => (int) filesize($mp4),
            'duration_ms' => (int) ($measured['duration_ms'] ?? 0),
            'expected_duration_ms' => intdiv((int) $made['frames'] * 1000, $fps),
            'frames' => (int) ($measured['frames'] ?? 0),
            'expected_frames' => (int) $made['frames'],
            'width' => (int) ($measured['width'] ?? 0),
            'height' => (int) ($measured['height'] ?? 0),
            'fps' => $fps,
            'codec' => (string) ($measured['codec'] ?? ''),
            'pixel_format' => (string) ($measured['pixel_format'] ?? ''),
            'check' => ['version' => $made['check']['version'] ?? null, 'passed' => true, 'decoded' => (bool) ($made['check']['decode']['ok'] ?? false)],
        ];
        $report = $made['report'];

        if (is_array($report)) {
            $report['layers']['file'] = ['ok' => true, 'problems' => [], 'frames' => $file['frames'], 'width' => $file['width'], 'height' => $file['height'], 'fps' => $fps, 'codec' => $file['codec']];
        }

        return [
            'format' => self::FILM_FORMAT,
            'label' => self::LABEL,
            'purpose' => 'motion_reference',
            'project_id' => $projectId,
            'key' => $key,
            'composer' => self::COMPOSER,
            'method' => $method,
            'source' => $timeline['source'],
            'total_ms' => (int) $timeline['total_ms'],
            'preset' => (string) $preset['id'],
            'renderer' => $method === self::METHOD_SEQUENCE ? Video3DRenderService::rendererVersion() : null,
            'shots' => $parts,
            'report' => $report,
            'seek_check' => $method === self::METHOD_SEQUENCE
                ? (is_array($made['seek_check'] ?? null) ? $made['seek_check'] : ['status' => 'not_checked', 'mode' => null])
                : ['status' => 'per_shot', 'mode' => null, 'shots' => array_map(static fn (array $child): array => ['shot_id' => $child['shot_id'], 'render_id' => $child['render_id'], 'seek_check' => $child['seek_check']], $children)],
            'file' => $file,
            'created_at' => now()->format(DATE_ATOM),
            'created_by' => $requesterId,
        ];
    }

    /**
     * @param  array<string, mixed>  $report  a sequence report
     * @return list<array<string, mixed>> every error of a failing layer of the report, each with every field of CONTRACT §4
     */
    private static function failing(array $report): array
    {
        $found = [];

        foreach (['data', 'executable', 'performance'] as $layer) {
            if (($report['layers'][$layer]['ok'] ?? true) !== false) {
                continue;
            }

            foreach ((array) ($report['layers'][$layer]['problems'] ?? []) as $problem) {
                if (is_array($problem) && ($problem['severity'] ?? 'error') !== 'warning') {
                    $found[] = $problem + ['code' => 'execution.sequence_invalid', 'severity' => 'error', 'shot_id' => null, 'step_id' => null, 'actor' => null, 'event_ids' => [], 'binding_id' => null, 't_ms' => null, 'frame' => null, 'path' => '', 'expected' => null, 'actual' => null, 'message' => ''];
                }
            }
        }

        return $found;
    }

    /**
     * @return ?array<string, mixed> the manifest kept beside the stored file of that key
     */
    private function manifestOf(string $projectId, string $key): ?array
    {
        $file = $this->directory($projectId).DIRECTORY_SEPARATOR.$key.DIRECTORY_SEPARATOR.self::MANIFEST;
        $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($manifest) ? $manifest : null;
    }

    /**
     * @return array{disk: string, path: string} where the MP4 of a stored composition is, on the disk of the 3D module
     */
    private function videoPath(string $projectId, string $key): array
    {
        return ['disk' => (string) config('video.moto3d.disk'), 'path' => (string) config('video.moto3d.work_dir').'/'.$projectId.'/3d/'.self::DIRECTORY.'/'.$key.'/'.self::VIDEO];
    }

    /**
     * Removes the work directory of one composition and nothing outside the timeline directory; Chrome on Windows may hold
     * its profile a moment after exit.
     */
    private function removeWork(string $work): void
    {
        $real = realpath($work);

        if ($real === false || ! str_contains(str_replace('\\', '/', $real), '/3d/'.self::DIRECTORY.'/') || ! str_starts_with(basename($real), 'work-')) {
            return;
        }

        for ($try = 0; $try < 5 && is_dir($real); $try++) {
            File::deleteDirectory($real);

            if (is_dir($real)) {
                usleep(400000);
            }
        }
    }

    /** @return ?string a hash without its "sha256:" prefix, null for anything that is no string */
    private static function bare(mixed $hash): ?string
    {
        return is_string($hash) && $hash !== '' ? (string) preg_replace('/^sha256:/', '', $hash) : null;
    }

    /**
     * Joins the finished motion reference exports of every shot, in the order of the timeline, into one MP4 by stream copy: no
     * re-encode, cuts only, no shot retimed. The same exports of the same shot plan give the same file, made once.
     *
     * @return array<string, mixed> the stored reference as references() lists it, plus reused: whether it was already there
     *
     * @throws RuntimeException in Vietnamese when a plan in the timeline needs an update — by what the records pinned: its status or the status of its 3D model, the approved shot plan it was planned on, the model it pins; every such shot is named — when a shot lacks a finished export of its approved plan, the timeline has a transition or a kept interval a stream copy cannot make, a file is gone or changed, or FFmpeg refuses; nothing is left behind. And when the approved sources of a shot or of the 3D model, read again at this click for every shot of the timeline in one read (the strict check, Video3DRenderService::changedSources()), are no longer the ones a plan or its model pinned: those records are marked as needing an update, the shots are named with what changed, and nothing is joined nor an earlier file handed back
     */
    public function concat(string $projectId, ?string $requesterId = null): array
    {
        $timeline = $this->read($projectId);

        if (! $timeline['supported']) {
            throw new RuntimeException((string) $timeline['error']);
        }

        $stale = array_values(array_filter($timeline['missing'], static fn (array $row): bool => $row['code'] === 'stale'));

        if ($stale !== []) {
            throw new RuntimeException('Chưa ghép được '.self::LABEL.': '.count($stale).' shot có kế hoạch 3D cần cập nhật vì nguồn đã đổi — '.implode(' ', array_column($stale, 'message')).' Video đã xuất của các shot đó không còn đúng nguồn; lập lại, duyệt và xuất lại rồi mới ghép.');
        }

        $reference = $timeline['reference'];

        if (! $reference['ready']) {
            throw new RuntimeException('Chưa ghép được '.self::LABEL.': '.implode(' ', $reference['reasons']));
        }

        $changed = $this->renders->changedSources($projectId, array_map(static fn (array $shot): array => $timeline['records'][$shot['shot_id']], $timeline['shots']));

        if ($changed !== []) {
            throw new RuntimeException('Chưa ghép được '.self::LABEL.': nguồn đã duyệt của '.count($changed).' shot đã đổi sau khi lập kế hoạch 3D ('.implode(', ', array_column($changed, 'shot_id')).') — '.implode(' ', array_values(array_unique(array_column($changed, 'message')))).' Video đã xuất của các shot đó không còn đúng nguồn; lập lại, duyệt và xuất lại rồi mới ghép.');
        }

        $key = (string) $reference['key'];
        $stored = $this->stored($projectId, $key, $key);

        if ($stored !== null) {
            return $stored + ['reused' => true];
        }

        $disk = $this->storage->disk((string) config('video.veo.disk'));

        if (! $disk instanceof FilesystemAdapter || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new RuntimeException('Đĩa lưu video tham chiếu không phải đĩa cục bộ — chưa ghép được trên máy này.');
        }

        $files = [];
        $parts = [];

        foreach ($timeline['shots'] as $shot) {
            $export = $shot['export'];
            $path = (string) $export['path'];

            if ($path === '' || ! $disk->exists($path)) {
                throw new RuntimeException('File Video tham chiếu chuyển động của '.$shot['shot_id'].' (lượt '.substr((string) $export['render_id'], 0, 8).') không còn trên đĩa — xuất lại shot này.');
            }

            if (! hash_equals((string) $export['sha256'], (string) hash_file('sha256', $disk->path($path)))) {
                throw new RuntimeException('File Video tham chiếu chuyển động của '.$shot['shot_id'].' đã khác bản lượt xuất ghi (sha256 lệch) — xuất lại shot này.');
            }

            $files[] = $disk->path($path);
            $parts[] = [
                'shot_id' => $shot['shot_id'],
                'offset_ms' => $shot['offset_ms'],
                'duration_ms' => $shot['used_duration_ms'],
                'transition_in' => $shot['transition_in']['kind'] ?? null,
                'render_id' => $export['render_id'],
                'sha256' => $export['sha256'],
                'frames' => $export['frames'],
                'plan' => array_intersect_key((array) $shot['plan'], array_flip(['id', 'revision', 'sha256'])),
                'model' => array_intersect_key((array) $shot['model'], array_flip(['id', 'revision', 'sha256'])),
            ];
        }

        $directory = $this->directory($projectId).DIRECTORY_SEPARATOR.$key;
        File::ensureDirectoryExists($directory);
        $temporary = $directory.DIRECTORY_SEPARATOR.'tmp-'.Str::uuid().'.mp4';
        $result = $this->concatenator->concat($files, $temporary);

        if (! $result->successful) {
            throw new RuntimeException('FFmpeg không ghép được '.count($files).' video tham chiếu ('.$result->code.'): '.implode('; ', $result->reasons).' — chưa có file nào được tạo.');
        }

        $manifest = [
            'format' => self::REFERENCE_FORMAT,
            'label' => self::LABEL,
            'purpose' => 'motion_reference',
            'project_id' => $projectId,
            'key' => $key,
            'method' => 'ffmpeg concat demuxer, stream copy, cuts only',
            'source' => $timeline['source'],
            'total_ms' => $timeline['total_ms'],
            'shots' => $parts,
            'file' => [
                'name' => self::VIDEO,
                'sha256' => $result->sha256,
                'bytes' => $result->bytes,
                'duration_ms' => $result->durationMs,
                'expected_duration_ms' => $result->expectedDurationMs,
                'frames' => $result->videoFrames,
                'expected_frames' => $result->expectedVideoFrames,
                'width' => $result->width,
                'height' => $result->height,
                'fps' => (int) $timeline['shots'][0]['export']['fps'],
            ],
            'created_at' => now()->format(DATE_ATOM),
            'created_by' => $requesterId,
        ];
        $video = $directory.DIRECTORY_SEPARATOR.self::VIDEO;

        if (is_file($video) && ($stored = $this->stored($projectId, $key, $key)) !== null) {
            @unlink($temporary);

            return $stored + ['reused' => true];
        }

        @unlink($video);

        if (! @rename($temporary, $video)) {
            @unlink($temporary);

            throw new RuntimeException('Không lưu được '.self::LABEL.' vào thư mục 3D của dự án.');
        }

        File::put($directory.DIRECTORY_SEPARATOR.self::MANIFEST, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::describe($manifest, $key) + ['reused' => false];
    }

    /**
     * @param  ?string  $currentKey  the key of the exports the timeline holds now; a reference of other exports is listed as not current
     * @return list<array{key: string, label: string, sha256: string, bytes: int, duration_ms: int, frames: int, width: int, height: int, fps: int, shots: int, shot_ids: list<string>, created_at: ?string, created_by: ?string, current: bool}> every whole-timeline reference video kept for the project, read from the metadata beside each file, newest first
     */
    public function references(string $projectId, ?string $currentKey = null): array
    {
        $found = [];

        foreach (glob($this->directory($projectId).DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $directory) {
            $stored = $this->stored($projectId, basename($directory), $currentKey);

            if ($stored !== null) {
                $found[] = $stored;
            }
        }

        usort($found, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $found;
    }

    /**
     * @return ?array{disk: string, path: string, name: string} where the MP4 of one stored whole-timeline reference is, null when the project has none with that key
     */
    public function referenceFile(string $projectId, string $key): ?array
    {
        if ($this->renders->unavailable() !== null || $this->stored($projectId, $key, null) === null) {
            return null;
        }

        return [
            'disk' => (string) config('video.moto3d.disk'),
            'path' => (string) config('video.moto3d.work_dir').'/'.$projectId.'/3d/'.self::DIRECTORY.'/'.$key.'/'.self::VIDEO,
            'name' => 'video-tham-chieu-chuyen-dong-toan-timeline-'.substr($key, 0, 8).'.mp4',
        ];
    }

    /**
     * @param  bool  $shown  read for the screen alone: the approved shot plan as it is stored, its sources not checked again
     * @return array<string, mixed> timeline(), with documents (the plan document of every ready shot, by shot id), manifests (the manifest of every model those plans pin, by model id) and records (the plan in use of every ready shot with the 3D model it pins, by shot id: what the strict check of the join reads the sources for)
     */
    private function read(string $projectId, bool $shown = false): array
    {
        if (($off = $this->renders->unavailable()) !== null) {
            return self::unsupported($off);
        }

        try {
            $approved = $shown ? $this->shots->stored($projectId) : $this->shots->approved($projectId);
        } catch (RuntimeException $e) {
            return self::unsupported('Chưa có kế hoạch shot đã duyệt để dựng timeline: '.$e->getMessage());
        }

        $film = \App\Video\Moto\MotoShotFilmSource::isPlan($approved['plan']);

        if ($film && ($profileProblem = \App\Video\Moto3D\Moto3DFilmShotSource::profileProblem($approved['plan'])) !== null) {
            return self::unsupported($profileProblem);
        }

        $rows = array_values(array_filter((array) ($approved['plan']['shots'] ?? []), 'is_array'));
        $token = (array) $approved['token'];
        $selected = $this->plans->selectedShotPlansOfProject($projectId)->keyBy(static fn (Video3DShotPlan $plan): string => (string) $plan->shot_id);
        $histories = $this->renders->historyOfShots($projectId, array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $rows));
        $policy = $this->transitionPolicy($projectId);
        $tolerance = (int) Video3DTaskSupport::preset((int) ($rows[0]['timeline']['fps'] ?? Moto3DShotDraft::FPS))['duration_tolerance_ms'];
        $models = [];
        $shots = [];
        $documents = [];
        $executions = [];
        $records = [];
        $manifests = [];
        $missing = [];
        $problems = [];
        $cursor = 0;
        $frameCursor = 0;
        $policyFps = $film && is_int($approved['plan']['frame_policy']['fps'] ?? null) ? $approved['plan']['frame_policy']['fps'] : null;

        foreach ($rows as $index => $row) {
            $shotId = (string) ($row['id'] ?? '');
            $render = $film ? (int) ceil($row['timeline']['frame_count'] * 1000 / (int) ($row['timeline']['fps'] ?? Moto3DShotDraft::FPS)) : self::ms($row['render_duration_ms'] ?? null);
            $usedStart = self::ms($row['used_start_ms'] ?? null) ?? 0;
            $used = $film ? (int) $row['timeline']['duration_ms'] : (self::ms($row['used_duration_ms'] ?? null) ?? $render);
            $in = $film ? (int) $row['timeline']['film_start_ms'] : self::ms($row['tl_in_ms'] ?? null);
            $out = $film ? (int) $row['timeline']['film_end_ms'] : self::ms($row['tl_out_ms'] ?? null);

            if ($used === null || $used <= 0) {
                $problems[] = self::problem('duration_unknown', $shotId, "Kế hoạch shot không ghi thời lượng của {$shotId} (render_duration_ms, used_duration_ms) — không đặt được shot lên timeline.");
            } elseif (($in !== null && $in !== $cursor) || ($out !== null && $out !== ($in ?? $cursor) + $used)) {
                $problems[] = self::problem('timeline_mismatch', $shotId, "Shot {$shotId} nằm ".json_encode($in).'–'.json_encode($out)." ms trên timeline của kế hoạch shot, nhưng sau các shot trước nó phải bắt đầu ở {$cursor} ms và dài {$used} ms.");
            }

            $frames = $film ? self::frameProblem($shotId, (array) $row['timeline'], $frameCursor, $cursor, $used, $policyFps) : null;

            if (is_string($frames['problem'] ?? null)) {
                $problems[] = self::problem('timeline_mismatch', $shotId, $frames['problem']);
            }

            $frameCursor = $film ? (int) $row['timeline']['end_frame'] : $frameCursor;

            $transition = $index === 0 ? null : self::transition($row['transition_in'] ?? null, $policy);

            if (($transition['problem'] ?? null) !== null) {
                $problems[] = self::problem('transition', $shotId, "Chuyển cảnh vào {$shotId}: {$transition['problem']}");
            }

            $plan = $selected->get($shotId);
            $document = (array) $plan?->plan_json;
            $model = null;

            if ($plan !== null) {
                $modelId = (string) $plan->model_id;
                $models[$modelId] ??= $this->models->findForProject($projectId, $modelId) ?? false;
                $model = $models[$modelId] === false ? null : $models[$modelId];
            }

            $latest = $plan === null ? $this->plans->latestOfShot($projectId, $shotId) : null;
            $reason = self::reason($shotId, $plan, $latest, $model, $token, $usedStart, $used);
            $exports = ['export' => null, 'finished' => [], 'job' => null];

            if ($reason === null) {
                $documents[$shotId] = $document;
                $executions[$shotId] = $plan->execution_json;
                $records[$shotId] = [$plan, $model];
                $manifests[(string) $model->id] ??= (array) $model->manifest_json;
                $exports = self::exportsOf($plan, $histories[$shotId] ?? []);

                if ($film && is_array($exports['export']) && (int) ($exports['export']['frames'] ?? 0) !== $row['timeline']['frame_count']) {
                    $problems[] = self::problem('frame_count_mismatch', $shotId, 'Video 3D không có đúng '.$row['timeline']['frame_count'].' frame mà handoff đã phân bổ.');
                }
            } else {
                $missing[] = ['shot_id' => $shotId] + $reason;
            }

            $shots[] = [
                'order' => $index + 1,
                'shot_id' => $shotId,
                'scene_id' => isset($row['scene']) ? (string) $row['scene'] : null,
                'purpose' => is_string($row['purpose'] ?? null) ? $row['purpose'] : null,
                'offset_ms' => $cursor,
                'tl_in_ms' => $in,
                'tl_out_ms' => $out,
                'render_duration_ms' => $render,
                'used_start_ms' => $usedStart,
                'used_duration_ms' => $used,
                'frames' => $frames === null ? null : array_diff_key($frames, ['problem' => true]),
                'transition_in' => $transition,
                'plan' => $plan === null ? null : [
                    'id' => (string) $plan->id,
                    'revision' => (int) $plan->revision,
                    'sha256' => (string) $plan->plan_sha256,
                    'execution_sha256' => is_string($plan->execution_sha256) && $plan->execution_sha256 !== '' ? (string) $plan->execution_sha256 : null,
                    'status' => (string) $plan->status,
                    'duration_ms' => self::ms($document['output']['duration_ms'] ?? null),
                    'fps' => self::ms($document['output']['fps'] ?? null),
                    'approved_at' => $plan->approved_at?->toDateTimeString(),
                ],
                'latest_status' => $latest === null ? null : (string) $latest->status,
                'warnings' => count(Video3DShotService::referenceWarnings((array) (($plan ?? $latest)?->validation_json ?? []))),
                'ready' => $reason === null,
                'reason' => $reason,
                'model' => $model === null ? null : ['id' => (string) $model->id, 'revision' => (int) $model->revision, 'sha256' => (string) $model->model_sha256, 'status' => (string) $model->status],
            ] + $exports;
            $cursor += max(0, (int) $used);
        }

        foreach ($shots as $index => $shot) {
            $fadeIn = ($shot['transition_in']['effect'] ?? null) === 'dip' ? (int) $shot['transition_in']['each_side_ms'] : 0;
            $fadeOut = ($shots[$index + 1]['transition_in']['effect'] ?? null) === 'dip' ? (int) $shots[$index + 1]['transition_in']['each_side_ms'] : 0;

            if ($fadeIn + $fadeOut > (int) $shot['used_duration_ms']) {
                $problems[] = self::problem('transition', $shot['shot_id'], "Shot {$shot['shot_id']} dài {$shot['used_duration_ms']} ms không đủ chỗ cho dip {$fadeIn} ms vào và {$fadeOut} ms ra.");
            }
        }

        if ($rows === []) {
            $problems[] = self::problem('no_shots', 'timeline', 'Kế hoạch shot đã duyệt không có shot nào.');
        }

        $continuity = [];

        foreach ($shots as $index => $shot) {
            if ($index === 0) {
                continue;
            }

            $before = $shots[$index - 1];
            $first = $documents[$before['shot_id']] ?? null;
            $second = $documents[$shot['shot_id']] ?? null;
            $carried = $rows[$index]['carried_from']['shot'] ?? null;
            $endMs = (int) $before['used_start_ms'] + max(0, (int) $before['used_duration_ms']);
            $startMs = (int) $shot['used_start_ms'];
            $links = self::links((string) $before['shot_id'], (string) $shot['shot_id'], $executions[$before['shot_id']] ?? null, $executions[$shot['shot_id']] ?? null);
            $continuous = $film && in_array($shot['transition_in']['kind'] ?? null, Moto3DFilmShotSource::CONTINUOUS, true);
            $sameSet = $first !== null && $second !== null && self::transform($first, $second)['kind'] === 'identity';
            $moving = $film && $sameSet && Moto3DFilmShotSource::opensMoving((array) $rows[$index], (string) $before['shot_id'], is_array($rows[$index - 1] ?? null) ? $rows[$index - 1] : null);
            $inPlace = $film && $sameSet && Moto3DFilmShotSource::opensInPlace((array) $rows[$index], ['id' => (string) $before['shot_id'], 'scene' => $rows[$index - 1]['scene'] ?? null] + Moto3DFilmShotSource::opening((array) $rows[$index - 1]));

            if ($moving && is_array($shots[$index]['transition_in'])) {
                $shots[$index]['transition_in']['opens_moving'] = true;
            }

            $broken = $film && ($links !== [] || $continuous || $moving || $inPlace) && $first !== null && $second !== null
                ? self::linkProblems((string) $before['shot_id'], (string) $shot['shot_id'], $links, ['plan' => $first, 'execution' => (array) ($executions[$before['shot_id']] ?? []), 'at_ms' => $endMs], ['plan' => $second, 'execution' => (array) ($executions[$shot['shot_id']] ?? []), 'at_ms' => $startMs], $sameSet, $continuous, $moving, $inPlace)
                : [];
            $problems = [...$problems, ...$broken];
            $continuity[] = [
                'from' => $before['shot_id'],
                'to' => $shot['shot_id'],
                'at_ms' => $shot['offset_ms'],
                'transition' => $shot['transition_in']['kind'] ?? null,
                'same_scene' => $before['scene_id'] !== null && $before['scene_id'] === $shot['scene_id'],
                'carried' => is_string($carried) && $carried === $before['shot_id'],
                'locations' => [$first['sources']['location_id'] ?? null, $second['sources']['location_id'] ?? null],
                'compared' => $first !== null && $second !== null,
                'used' => ['from_ms' => $endMs, 'to_ms' => $startMs],
                'transform' => $first !== null && $second !== null ? self::transform($first, $second) : null,
                'required' => $links !== [] || $continuous || $moving,
                'continuous' => $continuous,
                'moving' => $moving,
                'links' => $links,
                'differences' => $first !== null && $second !== null ? self::differences($first, $second, $endMs, $startMs) : [],
                'problems' => $broken,
            ];
        }

        $planFrames = $film && is_int($approved['plan']['film']['total_frames'] ?? null) ? $approved['plan']['film']['total_frames'] : null;

        if ($planFrames !== null && $rows !== [] && $planFrames !== $frameCursor) {
            $problems[] = self::problem('total_mismatch', 'timeline', "Các shot cộng lại {$frameCursor} khung, phim đã duyệt ghi {$planFrames} khung.");
        }

        $ready = $missing === [] && $problems === [];
        $planTotal = self::ms($approved['plan']['film']['total_ms'] ?? $approved['plan']['total_ms'] ?? null);

        if ($planTotal !== null && $planTotal !== $cursor && ! in_array('duration_unknown', array_column($problems, 'code'), true)) {
            $problems[] = self::problem('total_mismatch', 'timeline', "Các shot cộng lại {$cursor} ms, kế hoạch shot ghi {$planTotal} ms.");
            $ready = false;
        }

        $reference = self::referenceState($projectId, $token, $shots, $ready, $tolerance, array_column(array_filter($problems, static fn (array $row): bool => $row['code'] === 'continuity_mismatch'), 'message'));

        return [
            'supported' => true,
            'error' => null,
            'format' => self::FORMAT,
            'source' => ['stage_id' => (string) $approved['stage_id'], 'revision' => (int) $approved['revision'], 'content_hash' => (string) ($token['content_hash'] ?? '')],
            'total_ms' => $cursor,
            'plan_total_ms' => $planTotal,
            'ready' => $ready,
            'missing' => $missing,
            'problems' => $problems,
            'shots' => $shots,
            'transitions' => $policy,
            'continuity' => $continuity,
            'reference' => $reference + ['files' => $this->references($projectId, $reference['key'])],
            'documents' => $documents,
            'executions' => $executions,
            'manifests' => $manifests,
            'records' => $records,
        ];
    }

    /**
     * @return array<string, mixed> timeline() of a project whose timeline cannot be read at all, with why
     */
    private static function unsupported(string $error): array
    {
        return [
            'supported' => false, 'error' => $error, 'format' => self::FORMAT, 'source' => null, 'total_ms' => 0, 'plan_total_ms' => null, 'ready' => false,
            'missing' => [], 'problems' => [], 'shots' => [], 'transitions' => ['allowed' => [], 'dip' => null, 'problem' => null], 'continuity' => [],
            'reference' => ['ready' => false, 'reasons' => [], 'key' => null, 'files' => []], 'documents' => [], 'executions' => [], 'manifests' => [], 'records' => [],
        ];
    }

    /**
     * @return array{allowed: list<string>, dip: ?array{each_side_ms: int, colour: string}, problem: ?string} the transitions of the Phase 11 film policy in force for the project; with a problem when the policy cannot be read, and then only a transition that needs no number of it can be shown
     */
    private function transitionPolicy(string $projectId): array
    {
        try {
            $transitions = (array) ($this->films->contract($projectId)['policy']['transitions'] ?? []);
        } catch (Throwable $e) {
            return ['allowed' => [], 'dip' => null, 'problem' => $e->getMessage()];
        }

        $each = self::ms($transitions['dip']['each_side_ms'] ?? null);

        return [
            'allowed' => array_values(array_filter((array) ($transitions['allowed'] ?? []), 'is_string')),
            'dip' => $each === null || $each <= 0 ? null : ['each_side_ms' => $each, 'colour' => (string) ($transitions['dip']['colour'] ?? 'black')],
            'problem' => null,
        ];
    }

    /**
     * @param  mixed  $in  transition_in of a shot of the approved shot plan
     * @param  array{allowed: list<string>, dip: ?array{each_side_ms: int, colour: string}, problem: ?string}  $policy
     * @return array{kind: ?string, effect: ?string, each_side_ms: ?int, colour: ?string, problem: ?string} the transition into a shot as the film cuts it: the kind the shot plan names, the effect MotoFilmPlanBuilder gives that kind and, for a dip, the length and colour of the film policy; a problem instead of an effect when the film could not cut it — never replaced by a cut
     */
    private static function transition(mixed $in, array $policy): array
    {
        $kind = is_array($in) && is_string($in['kind'] ?? null) ? $in['kind'] : null;
        $none = static fn (string $problem): array => ['kind' => $kind, 'effect' => null, 'each_side_ms' => null, 'colour' => null, 'problem' => $problem];
        $effect = $kind === null ? null : (MotoFilmPlanBuilder::EFFECTS[$kind] ?? null);

        return match (true) {
            $kind === null => $none('kế hoạch shot không nói chuyển cảnh vào shot này.'),
            $effect === null => $none('chuyển cảnh '.$kind.' không phải loại bộ dựng phim biết ('.implode(', ', array_keys(MotoFilmPlanBuilder::EFFECTS)).') — không thay bằng cut.'),
            $policy['problem'] === null && ! in_array($kind, $policy['allowed'], true) => $none('chuyển cảnh '.$kind.' không có trong chính sách Phase 11 ('.implode(', ', $policy['allowed']).') — không thay bằng cut.'),
            $effect === 'straight' => ['kind' => $kind, 'effect' => 'straight', 'each_side_ms' => null, 'colour' => null, 'problem' => null],
            $policy['dip'] === null => $none('chuyển cảnh '.$kind.' cần độ dài của chính sách Phase 11 — chưa đọc được'.($policy['problem'] === null ? '.' : ': '.$policy['problem'])),
            default => ['kind' => $kind, 'effect' => $effect, 'each_side_ms' => $policy['dip']['each_side_ms'], 'colour' => $policy['dip']['colour'], 'problem' => null],
        };
    }

    /**
     * @param  ?Video3DShotPlan  $plan  the plan in use of the shot
     * @param  ?Video3DShotPlan  $latest  the newest plan of a shot with no plan in use
     * @param  ?Video3DModel  $model  the 3D model the plan in use pins
     * @param  array<string, mixed>  $token  the token of the approved shot plan
     * @param  ?int  $used  how long the film keeps the shot
     * @return ?array{code: string, message: string} why the shot has no approved 3D plan the timeline can show — no_plan, not_approved, stale, invalid, model or duration — or null when it has one. A plan is held to the pins an export of it is held to: its status, the approved shot plan it was planned on and the model it pins
     */
    public static function reason(string $shotId, ?Video3DShotPlan $plan, ?Video3DShotPlan $latest, ?Video3DModel $model, array $token, int $usedStart, ?int $used): ?array
    {
        $say = static fn (string $code, string $message): array => ['code' => $code, 'message' => $shotId.': '.$message];

        if ($plan === null) {
            return $latest === null
                ? $say('no_plan', 'chưa có kế hoạch chuyển động 3D — lập và duyệt ở khối “Tham chiếu chuyển động 3D” của shot.')
                : $say('not_approved', 'kế hoạch 3D bản '.$latest->revision.' đang ở trạng thái '.$latest->status.', chưa bản nào được duyệt.');
        }

        $subject = 'kế hoạch 3D bản '.$plan->revision;
        $document = (array) $plan->plan_json;
        $pinned = (array) ($document['sources']['shot_token'] ?? []);
        $duration = self::ms($document['output']['duration_ms'] ?? null);

        return match (true) {
            $plan->status === Video3DShotPlan::STATUS_STALE => $say('stale', $subject.' cần cập nhật vì nguồn đã đổi — lập lại và duyệt bản mới.'),
            $plan->status !== Video3DShotPlan::STATUS_APPROVED => $say('not_approved', $subject.' chưa được duyệt (đang ở trạng thái '.$plan->status.').'),
            $document === [] || ($document['shot_id'] ?? null) !== $shotId || $duration === null || $duration <= 0 => $say('invalid', $subject.' không có dữ liệu của shot này.'),
            ($pinned['stage_id'] ?? null) !== ($token['stage_id'] ?? null) || ! hash_equals((string) ($token['content_hash'] ?? ''), (string) ($pinned['content_hash'] ?? '')) => $say('stale', $subject.' lập trên một kế hoạch shot khác bản đang duyệt — lập lại kế hoạch 3D.'),
            $model === null => $say('model', $subject.' không còn mô hình 3D mà nó dựa vào.'),
            $model->status === Video3DModel::STATUS_STALE => $say('stale', 'mô hình 3D bản '.$model->revision.' của '.$subject.' cần cập nhật vì nguồn đã đổi.'),
            $model->status !== Video3DModel::STATUS_APPROVED || (array) $model->manifest_json === [] => $say('model', 'mô hình 3D bản '.$model->revision.' của '.$subject.' chưa được duyệt hoặc đã bị thay (trạng thái '.$model->status.').'),
            ($document['model_id'] ?? null) !== (string) $model->id || preg_replace('/^sha256:/', '', (string) ($document['model_sha256'] ?? '')) !== (string) $model->model_sha256 => $say('stale', $subject.' ghim một mô hình 3D khác bản nó dựa vào — lập lại kế hoạch 3D.'),
            $used !== null && $usedStart + $used > $duration => $say('duration', $subject.' dài '.$duration.' ms, timeline giữ đoạn ['.$usedStart.', '.($usedStart + $used).') ms của shot — không kéo dài, không lặp.'),
            default => null,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $history  every export of the shot of the plan, newest first (Video3DRenderService::historyOfShots(), read once for every shot of the timeline)
     * @return array{export: ?array{render_id: string, path: string, sha256: string, bytes: int, duration_ms: int, frames: int, fps: int, width: int, height: int, created_at: ?string}, finished: list<string>, job: ?array{render_id: string, status: string, message: string}} the motion reference exports of exactly that plan (id and hash): the newest finished one (null when it has none), every finished one by render id newest first, and the newest export when it was asked after the newest finished one and is waiting, running or failed (null otherwise)
     */
    public static function exportsOf(Video3DShotPlan $plan, array $history): array
    {
        $export = null;
        $finished = [];
        $job = null;

        foreach ($history as $row) {
            if (($row['plan']['id'] ?? null) !== (string) $plan->id || ($row['plan']['sha256'] ?? null) !== (string) $plan->plan_sha256) {
                continue;
            }

            if ($row['status'] === 'succeeded' && $row['artifact'] !== null) {
                $finished[] = (string) $row['render_id'];
                $export ??= ['render_id' => (string) $row['render_id']] + array_intersect_key($row['artifact'], array_flip(['path', 'sha256', 'bytes', 'duration_ms', 'frames', 'fps', 'width', 'height'])) + ['created_at' => $row['created_at']];
            } elseif ($export === null && $job === null && in_array($row['status'], ['queued', 'running', 'failed'], true)) {
                $job = ['render_id' => (string) $row['render_id'], 'status' => (string) $row['status'], 'message' => (string) ($row['error']['message'] ?? $row['message'] ?? '')];
            }
        }

        return ['export' => $export, 'finished' => $finished, 'job' => $job];
    }

    /**
     * @param  array<string, mixed>  $token  the token of the approved shot plan
     * @param  list<array<string, mixed>>  $shots
     * @param  list<string>  $broken  the continuity problems of the timeline (linkProblems()), which block it as well
     * @return array{ready: bool, reasons: list<string>, key: ?string} whether the whole-timeline reference can be joined by stream copy now, every reason it cannot, and the key of the exports it would join
     */
    private static function referenceState(string $projectId, array $token, array $shots, bool $ready, int $tolerance, array $broken = []): array
    {
        $reasons = [];
        $without = [];
        $pins = [];

        if (! $ready) {
            $reasons = $broken === [] ? ['Timeline chưa đủ kế hoạch 3D đã duyệt.'] : ['Hành động nối qua ranh giới shot không liên tục: '.implode(' ', $broken)];
        }

        if (count($shots) < 2) {
            $reasons[] = 'Timeline chỉ có '.count($shots).' shot — video tham chiếu của shot đó đã là toàn timeline.';
        }

        foreach ($shots as $shot) {
            $export = $shot['export'];

            if (($shot['transition_in']['effect'] ?? 'straight') !== 'straight') {
                $reasons[] = 'Chuyển cảnh vào '.$shot['shot_id'].' là '.json_encode($shot['transition_in']['kind']).' — ghép stream copy chỉ nối thẳng.';
            }

            if (! $shot['ready']) {
                continue;
            }

            if ($export === null) {
                $without[] = $shot['shot_id'];
            } elseif ($shot['used_start_ms'] !== 0 || abs((int) $export['duration_ms'] - (int) $shot['used_duration_ms']) > $tolerance) {
                $reasons[] = 'Timeline giữ ['.$shot['used_start_ms'].', '.($shot['used_start_ms'] + $shot['used_duration_ms']).') ms của '.$shot['shot_id'].', file xuất dài '.$export['duration_ms'].' ms — ghép stream copy không cắt trong file.';
            } else {
                $pins[] = [$shot['shot_id'], $export['render_id'], $export['sha256']];
            }
        }

        if ($without !== []) {
            $reasons[] = 'Chưa có Video tham chiếu chuyển động xuất xong từ kế hoạch 3D đang dùng của: '.implode(', ', $without).'.';
        }

        return [
            'ready' => $reasons === [],
            'reasons' => $reasons,
            'key' => $reasons === [] ? hash('sha256', (string) json_encode([self::REFERENCE_FORMAT, $projectId, $token['stage_id'] ?? null, $token['content_hash'] ?? null, $pins])) : null,
        ];
    }

    /**
     * Structure comparison of two consecutive plans on the ranges the timeline uses: where a shot leaves things at the end of
     * the part the film keeps of it against where the next one finds them at the start of the part the film keeps of it.
     *
     * @param  array<string, mixed>  $before  the plan document of a shot
     * @param  array<string, mixed>  $after  the plan document of the shot that follows it
     * @param  int  $endMs  the end of the used range of the first shot, in its own time
     * @param  int  $startMs  the start of the used range of the second shot, in its own time
     * @return list<array{kind: string, subject: string, field: string, from: mixed, to: mixed}> every difference as a fact: the model pinned; per part whether it is listed, its parent, variant and visibility (partsAt(): final_state and initial_state when a shot is used to its end or from its start); per tool the hand that holds it then; per character whether it is present
     */
    private static function differences(array $before, array $after, int $endMs, int $startMs): array
    {
        $found = [];
        $fact = static function (string $kind, string $subject, string $field, mixed $from, mixed $to) use (&$found): void {
            if ($from !== $to) {
                $found[] = ['kind' => $kind, 'subject' => $subject, 'field' => $field, 'from' => $from, 'to' => $to];
            }
        };
        $fact('model', 'model', 'model_sha256', $before['model_sha256'] ?? null, $after['model_sha256'] ?? null);
        $end = self::partsAt($before, $endMs, true);
        $start = self::partsAt($after, $startMs, false);
        $ids = array_map('strval', array_keys($end + $start));
        sort($ids, SORT_NATURAL);

        foreach ($ids as $id) {
            if (! isset($end[$id], $start[$id])) {
                $fact('part', $id, 'listed', isset($end[$id]), isset($start[$id]));

                continue;
            }

            foreach (['parent', 'variant', 'visible'] as $field) {
                $fact('part', $id, $field, $end[$id][$field] ?? null, $start[$id][$field] ?? null);
            }
        }

        $heldEnd = self::heldTools($before, $endMs);
        $heldStart = self::heldTools($after, $startMs);
        $tools = array_keys($heldEnd + $heldStart);
        sort($tools);

        foreach ($tools as $tool) {
            $fact('held', $tool, 'holder', $heldEnd[$tool] ?? null, $heldStart[$tool] ?? null);
        }

        $leaving = array_map('strval', array_column(array_filter((array) ($before['final_state']['characters'] ?? []), 'is_array'), 'id'));
        $entering = array_map('strval', array_column(array_filter((array) ($after['initial_state']['characters'] ?? []), 'is_array'), 'id'));
        $people = array_values(array_unique([...$leaving, ...$entering]));
        sort($people);

        foreach ($people as $person) {
            $fact('character', $person, 'present', in_array($person, $leaving, true), in_array($person, $entering, true));
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  int  $limit  a time of the shot: the end of its used range, or the start of it
     * @return array<string, string> the hand that holds each tool then, by the attachments of the plan in time order up to that time; a part in a hand is read from its parent instead
     */
    private static function heldTools(array $plan, int $limit): array
    {
        $rows = array_values(array_filter((array) ($plan['attachments'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['child'] ?? null) && str_starts_with($row['child'], 'tool:') && is_string($row['parent'] ?? null)));
        usort($rows, static fn (array $a, array $b): int => ($a['t_ms'] ?? 0) <=> ($b['t_ms'] ?? 0));
        $parents = [];

        foreach ($rows as $row) {
            if (($row['t_ms'] ?? 0) <= $limit) {
                $parents[$row['child']] = $row['parent'];
            }
        }

        return array_filter($parents, static fn (string $parent): bool => str_starts_with($parent, 'hand:'));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  int  $t  a time of the shot
     * @param  bool  $atEnd  whether $t ends the used range (else it starts it)
     * @return array<string, array<string, mixed>> the parts as the plan has them at $t, by part id: final_state when the range ends at the duration, initial_state when it starts at 0; otherwise initial_state with the attachments of parts and the step keys of their visible and variant tracks up to $t (a key at or before $t holds, as the runtime reads them)
     */
    private static function partsAt(array $plan, int $t, bool $atEnd): array
    {
        $listed = static fn (string $state): array => array_column(array_filter((array) ($plan[$state]['parts'] ?? []), 'is_array'), null, 'part_id');
        $duration = self::ms($plan['output']['duration_ms'] ?? null);

        if ($atEnd && ($duration === null || $t >= $duration)) {
            return $listed('final_state');
        }

        if (! $atEnd && $t <= 0) {
            return $listed('initial_state');
        }

        $parts = $listed('initial_state');
        $attachments = array_values(array_filter((array) ($plan['attachments'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['child'] ?? null) && preg_match('/^part:(P\d+)$/', $row['child']) === 1 && is_string($row['parent'] ?? null)));
        usort($attachments, static fn (array $a, array $b): int => ($a['t_ms'] ?? 0) <=> ($b['t_ms'] ?? 0));

        foreach ($attachments as $row) {
            $id = substr((string) $row['child'], 5);

            if (($row['t_ms'] ?? 0) <= $t) {
                $parts[$id] = ['part_id' => $id, 'parent' => $row['parent']] + ($parts[$id] ?? ['variant' => null, 'visible' => true]);
            }
        }

        foreach ((array) ($plan['tracks'] ?? []) as $track) {
            $id = is_array($track) && preg_match('/^part:(P\d+)$/', (string) ($track['target'] ?? ''), $match) === 1 ? $match[1] : null;
            $field = is_array($track) ? ($track['property'] ?? null) : null;

            if ($id === null || ! isset($parts[$id]) || ! in_array($field, ['visible', 'variant'], true)) {
                continue;
            }

            $keys = array_values(array_filter((array) ($track['keys'] ?? []), static fn (mixed $key): bool => is_array($key) && is_numeric($key['t_ms'] ?? null) && ($field === 'visible' ? is_bool($key['value'] ?? null) : (($key['value'] ?? null) === null || is_string($key['value'])))));
            usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);

            foreach ($keys as $key) {
                if ($key['t_ms'] <= $t) {
                    $parts[$id][$field] = $key['value'];
                }
            }
        }

        return $parts;
    }

    /**
     * The pinned frames of a shot of the film handoff against the frames the whole timeline shows it on: the half-open interval
     * [start_frame, end_frame) of frame_count frames at the rate of the frame policy, starting where the shot before it ends, and
     * the frames the sequence gives it from its milliseconds on the timeline (timeline-sequence.js sequenceRanges(): first frame
     * ceil(offset × fps / 1000), last ceil(end × fps / 1000) − 1) are the same frames, so no layer that times in milliseconds
     * moves a frame to the shot beside it.
     *
     * @param  array<string, mixed>  $timeline  the timeline of the shot in the handoff
     * @param  int  $frameCursor  the frame the shots before it end at
     * @param  int  $offsetMs  where the timeline places the shot, in ms
     * @param  ?int  $usedMs  how long the timeline keeps it, in ms
     * @param  ?int  $policyFps  the rate of the frame policy of the handoff, null when it carries none
     * @return array{start_frame: int, end_frame: int, frame_count: int, fps: int, problem: ?string}
     */
    private static function frameProblem(string $shotId, array $timeline, int $frameCursor, int $offsetMs, ?int $usedMs, ?int $policyFps): array
    {
        $start = (int) ($timeline['start_frame'] ?? -1);
        $end = (int) ($timeline['end_frame'] ?? -1);
        $count = (int) ($timeline['frame_count'] ?? -1);
        $fps = (int) ($timeline['fps'] ?? 0);
        $frames = ['start_frame' => $start, 'end_frame' => $end, 'frame_count' => $count, 'fps' => $fps];
        $shown = $usedMs === null || $fps <= 0 ? null : [intdiv($offsetMs * $fps + 999, 1000), intdiv(($offsetMs + $usedMs) * $fps + 999, 1000)];

        $problem = match (true) {
            $fps <= 0 || ($policyFps !== null && $fps !== $policyFps) => "Shot {$shotId} ghim {$fps} fps, chính sách khung của phim đã duyệt là ".json_encode($policyFps).' fps.',
            $start !== $frameCursor || $end - $start !== $count || $count <= 0 => "Shot {$shotId} ghim khung [{$start}, {$end}) ({$count} khung), nhưng sau các shot trước nó phải bắt đầu ở khung {$frameCursor} và kéo dài đúng số khung đã ghim.",
            $shown !== null && $shown !== [$start, $end] => "Shot {$shotId} ghim khung [{$start}, {$end}) nhưng timeline đặt nó ở {$offsetMs}–".($offsetMs + (int) $usedMs)." ms, tức khung [{$shown[0]}, {$shown[1]}) — các tầng tính theo ms lệch khung đã ghim.",
            default => null,
        };

        return $frames + ['problem' => $problem];
    }

    /**
     * @param  mixed  $before  the execution stored with the plan of the outgoing shot, or null
     * @param  mixed  $after  the execution stored with the plan of the incoming shot, or null
     * @return list<array{from_binding: string, to_binding: string, actor: string, progress_from: int|float|null, declared_in: string}> the links of continuous action across the boundary the sources establish: a binding of the incoming shot that continues a binding of the outgoing one, or one of the outgoing shot that continues into the incoming one (timeline-sequence.js continuityLinks())
     */
    private static function links(string $from, string $to, mixed $before, mixed $after): array
    {
        $plain = static fn (mixed $document): array => is_array($document) || is_object($document) ? (array) json_decode((string) json_encode($document), true) : [];
        $found = [];

        foreach ([[$plain($after), $from, $to, false], [$plain($before), $to, $from, true]] as [$execution, $other, $own, $forward]) {
            foreach ((array) ($execution['bindings'] ?? []) as $binding) {
                $continues = is_array($binding) ? ($binding['continues'] ?? null) : null;

                if (! is_array($continues) || ($continues['shot_id'] ?? null) !== $other || ! is_string($continues['binding_id'] ?? null) || ! is_string($binding['binding_id'] ?? null)) {
                    continue;
                }

                [$first, $second] = $forward ? [$binding['binding_id'], $continues['binding_id']] : [$continues['binding_id'], $binding['binding_id']];
                $found[$first.'|'.$second] ??= [
                    'from_binding' => $first,
                    'to_binding' => $second,
                    'actor' => (string) ($binding['actor'] ?? ''),
                    'progress_from' => is_int($continues['progress_from'] ?? null) || is_float($continues['progress_from'] ?? null) ? $continues['progress_from'] : null,
                    'declared_in' => $own,
                ];
            }
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * The continuity of the actions the sources carry across a boundary of a film, whatever its transition (a cut as
     * well): the outgoing shot at the end of its used range against the incoming one at the start of its used range
     * (Video3DShotService::continuityState(), in the frame transform() declares), for each link — the place, heading and
     * pose of the person who acts; the place, heading and rolled distance (the turn of the wheels) of the vehicle when it
     * acts or a binding of the link writes it, in one set; the action clock both bindings carry (the outgoing one ends
     * where the incoming one starts, at the share the link names) — within the continuity tolerance (Moto3DTolerances).
     *
     * At a boundary the source opens continuous (Moto3DFilmShotSource::opensContinuous()), whether or not an action goes on
     * across it, the incoming shot opens on the layout and the state the outgoing one ends on: both in one set; every person
     * of both shots at the same place, heading and pose; the vehicle at the same place, heading and rolled distance; every
     * part of both shots on the same parent, with the same variant and visibility; every person wearing and holding the
     * same items on the same slots and hands, and every target of both shots keeping the same marks (carriedGaps()).
     *
     * At a boundary the source opens on the vehicle still moving on (Moto3DFilmShotSource::opensMoving()), in one set, the
     * vehicle opens at the place, heading, rolled distance and speed the outgoing shot leaves it at, whatever the
     * transition: a cut neither stops it nor moves it on in time. The vehicle of a link is then compared once, there.
     * The speed is compared when the tolerance release the incoming execution pins has continuity.speed_mps.
     *
     * At a boundary the source opens in place (Moto3DFilmShotSource::opensInPlace()), in one set, the vehicle opens at the
     * place and heading the outgoing shot leaves it at: only the camera changes.
     *
     * At any of these boundaries in one set, every prop both shots stand where they opened them opens the incoming shot on
     * the parent, at the place and turned as the outgoing one leaves it (placedGaps()).
     *
     * @param  list<array<string, mixed>>  $links  links()
     * @param  array{plan: array<string, mixed>, execution: array<string, mixed>, at_ms: int}  $leaving  the outgoing shot at the end of its used range
     * @param  array{plan: array<string, mixed>, execution: array<string, mixed>, at_ms: int}  $entering  the incoming shot at the start of its used range
     * @param  bool  $continuous  whether the source opens the incoming shot continuous
     * @param  bool  $moving  whether the source opens the incoming shot on the vehicle still moving on from the outgoing one (Moto3DFilmShotSource::opensMoving()): in one set, the vehicle opens at the place, heading, rolled distance and speed it leaves at, whatever the transition
     * @param  bool  $inPlace  whether the source opens the incoming shot in place after the outgoing one (Moto3DFilmShotSource::opensInPlace())
     * @return list<array{code: string, subject: string, message: string}>
     */
    private static function linkProblems(string $from, string $to, array $links, array $leaving, array $entering, bool $sameSet, bool $continuous = false, bool $moving = false, bool $inPlace = false): array
    {
        $tolerance = Moto3DTolerances::get('continuity', Moto3DTolerances::pinOf($entering['execution']));
        $end = Video3DShotService::continuityState($leaving['plan'], $leaving['at_ms'], $sameSet, $leaving['execution']);
        $start = Video3DShotService::continuityState($entering['plan'], $entering['at_ms'], $sameSet, $entering['execution']);
        $bindings = static fn (array $execution): array => array_column(array_values(array_filter((array) ($execution['bindings'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['binding_id'] ?? null))), null, 'binding_id');
        $clock = static fn (array $binding): ?array => is_numeric($binding['parameters']['duration_ms'] ?? null) && is_numeric($binding['parameters']['progress_from_ms'] ?? null) && is_numeric($binding['parameters']['progress_to_ms'] ?? null) ? array_map('intval', array_intersect_key($binding['parameters'], array_flip(['duration_ms', 'progress_from_ms', 'progress_to_ms']))) : null;
        [$outgoing, $incoming] = [$bindings($leaving['execution']), $bindings($entering['execution'])];
        $found = [];

        if ($continuous) {
            $label = "Ranh giới continuous {$from} ({$leaving['at_ms']} ms) → {$to} ({$entering['at_ms']} ms)";
            $said = $sameSet ? self::stateGaps($end, $start, array_values(array_intersect(array_column($end['characters'], 'id'), array_column($start['characters'], 'id'))), true, $tolerance)
                : ['hai shot không đứng trong cùng một bối cảnh (địa điểm '.json_encode($leaving['plan']['sources']['location_id'] ?? null).' và '.json_encode($entering['plan']['sources']['location_id'] ?? null).'): chuyển continuous giữ nguyên bố cục và trạng thái.'];
            $parts = [array_column($end['parts'], null, 'part_id'), array_column($start['parts'], null, 'part_id')];

            foreach (array_intersect_key(...$parts) as $id => $row) {
                foreach (['parent', 'variant', 'visible'] as $field) {
                    if (($row[$field] ?? null) !== ($parts[1][$id][$field] ?? null)) {
                        $said[] = "part {$id}: {$field} là ".json_encode($row[$field] ?? null).' ở cuối nhưng '.json_encode($parts[1][$id][$field] ?? null).' ở đầu.';
                    }
                }
            }

            $said = [...$said, ...self::carriedGaps($end, $start, array_values(array_intersect(array_column($end['characters'], 'id'), array_column($start['characters'], 'id'))), $leaving, $entering)];

            foreach ($said as $message) {
                $found[] = self::problem('continuity_mismatch', $to, "{$label}: {$message}");
            }
        }

        if ($moving && $sameSet && ! $continuous) {
            foreach (self::stateGaps($end, $start, [], true, $tolerance) as $message) {
                $found[] = self::problem('continuity_mismatch', $to, "Ranh giới {$from} ({$leaving['at_ms']} ms) → {$to} ({$entering['at_ms']} ms), nguồn mở {$to} khi xe vẫn đang chạy tiếp: {$message}");
            }
        }

        if ($inPlace && $sameSet && ! $continuous && ! $moving) {
            foreach (self::stateGaps($end, $start, [], true, $tolerance) as $message) {
                $found[] = self::problem('continuity_mismatch', $to, "Ranh giới {$from} ({$leaving['at_ms']} ms) → {$to} ({$entering['at_ms']} ms), nguồn mở {$to} tại chỗ sau shot trước (cùng cảnh, địa điểm và zone; chỉ camera đổi): {$message}");
            }
        }

        foreach ($links as $link) {
            $first = $outgoing[$link['from_binding']] ?? null;
            $second = $incoming[$link['to_binding']] ?? null;
            $label = "Ranh giới {$from} ({$leaving['at_ms']} ms) → {$to} ({$entering['at_ms']} ms), {$link['from_binding']} → {$link['to_binding']}";
            $say = static function (string $message) use (&$found, $to, $label): void {
                $found[] = self::problem('continuity_mismatch', $to, "{$label}: {$message}");
            };

            if ($first === null || $second === null) {
                $say(($first === null ? $from : $to).' không có binding mà liên kết tiếp nối nói tới.');

                continue;
            }

            $actor = (string) $link['actor'];
            $writesVehicle = static fn (array $binding): bool => array_filter((array) ($binding['writes'] ?? []), static fn (mixed $write): bool => is_string($write) && str_starts_with($write, 'vehicle.')) !== [];

            foreach ($continuous && $sameSet ? [] : self::stateGaps($end, $start, preg_match('/^CH\d+$/', $actor) === 1 ? [$actor] : [], $sameSet && ! $moving && ($actor === 'vehicle' || $writesVehicle($first) || $writesVehicle($second)), $tolerance) as $message) {
                $say($message);
            }

            [$p, $q] = [$clock($first), $clock($second)];

            if ($p !== null && $q !== null && ($p['duration_ms'] !== $q['duration_ms'] || $p['progress_to_ms'] !== $q['progress_from_ms'])) {
                $say("đồng hồ action dừng ở {$p['progress_to_ms']}/{$p['duration_ms']} ms nhưng tiếp ở {$q['progress_from_ms']}/{$q['duration_ms']} ms: hai shot phải lấy hai khoảng liền nhau của cùng một action.");
            }

            if ($q !== null && is_numeric($link['progress_from'] ?? null) && abs((float) $link['progress_from'] - $q['progress_from_ms'] / max(1, $q['duration_ms'])) > (float) $tolerance['progress']) {
                $say("liên kết nói action đã chạy {$link['progress_from']} nhưng {$link['to_binding']} tiếp từ {$q['progress_from_ms']}/{$q['duration_ms']} ms.");
            }
        }

        if ($sameSet && ($continuous || $moving || $inPlace || $links !== [])) {
            foreach (self::placedGaps($end, $start, $tolerance) as $message) {
                $found[] = self::problem('continuity_mismatch', $to, "Ranh giới {$from} ({$leaving['at_ms']} ms) → {$to} ({$entering['at_ms']} ms): {$message}");
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $end  Video3DShotService::continuityState() of the outgoing shot at the end of its used range
     * @param  array<string, mixed>  $start  Video3DShotService::continuityState() of the incoming shot at the start of its used range
     * @param  array<string, mixed>  $tolerance  the continuity tolerances of the incoming execution (position_m, angle_deg)
     * @return list<string> the props both shots stand where they opened them (placed, Video3DShotService::placedAt()) that the incoming shot opens otherwise than the outgoing one leaves them: on another parent, or at a place or a turn about an axis past the tolerance
     */
    private static function placedGaps(array $end, array $start, array $tolerance): array
    {
        $was = array_column(array_values(array_filter((array) ($end['placed'] ?? []), 'is_array')), null, 'item');
        $turn = static fn (mixed $a, mixed $b): float => abs(fmod(fmod((float) $a - (float) $b, 360.0) + 540.0, 360.0) - 180.0);
        $said = [];

        foreach (array_filter((array) ($start['placed'] ?? []), 'is_array') as $row) {
            $before = $was[$row['item'] ?? ''] ?? null;

            if ($before === null) {
                continue;
            }

            if ($before['parent'] !== $row['parent']) {
                $said[] = "đạo cụ {$row['item']} ở {$before['parent']} lúc cuối nhưng ở {$row['parent']} lúc đầu.";

                continue;
            }

            $distance = sqrt(array_sum(array_map(static fn (int $i): float => ((float) $before['position'][$i] - (float) $row['position'][$i]) ** 2, [0, 1, 2])));
            $angle = max(array_map(static fn (int $i): float => $turn($before['rotation_deg'][$i], $row['rotation_deg'][$i]), [0, 1, 2]));

            if ($distance > (float) $tolerance['position_m']) {
                $said[] = "chỗ đặt {$row['item']} trên {$row['parent']} lệch ".round($distance, 4)." m, quá dung sai {$tolerance['position_m']} m.";
            }

            if ($angle > (float) $tolerance['angle_deg']) {
                $said[] = "hướng {$row['item']} trên {$row['parent']} lệch ".round($angle, 2)."°, quá dung sai {$tolerance['angle_deg']}°: không động tác nào xoay nó giữa hai shot.";
            }
        }

        return $said;
    }

    /**
     * @param  array<string, mixed>  $end  Video3DShotService::continuityState() of the outgoing shot at the end of its used range
     * @param  array<string, mixed>  $start  Video3DShotService::continuityState() of the incoming shot at the start of its used range
     * @param  list<string>  $people  the people of both shots
     * @param  array{plan: array<string, mixed>, execution: array<string, mixed>, at_ms: int}  $leaving  the outgoing shot
     * @param  array{plan: array<string, mixed>, execution: array<string, mixed>, at_ms: int}  $entering  the incoming shot
     * @return list<string> what the people of both shots wear and hold and the marks kept on a target both shots have (carried, Video3DShotService::carriedAt()) that the incoming shot does not open with as the outgoing one ends: an item on another slot or hand, or on none; a mark lost or one that was not there. An item the first frame of the incoming shot itself puts on a person whom the outgoing shot ends without it at all (initial_state.carried, from first_frame of that shot) is not a gap of the carry: the sources stage it anew, and its plan carries the planner.continuity_conflict the render policy rules on
     */
    private static function carriedGaps(array $end, array $start, array $people, array $leaving, array $entering): array
    {
        $said = [];
        $items = static fn (array $state, string $list, string $place): array => array_column(array_map(static fn (array $row): array => ['key' => $row['character'].'.'.$row[$place], 'item' => $row['item']], array_values(array_filter((array) ($state['carried'][$list] ?? []), static fn (mixed $row): bool => is_array($row) && in_array($row['character'] ?? null, $people, true)))), 'item', 'key');
        $shotId = (string) ($entering['plan']['shot_id'] ?? '');
        $ended = array_map(static fn (array $row): string => $row['character'].'|'.$row['item'], array_values(array_filter([...(array) ($end['carried']['worn'] ?? []), ...(array) ($end['carried']['held'] ?? [])], 'is_array')));

        foreach (['worn' => 'slot', 'held' => 'hand'] as $list => $place) {
            [$was, $is] = [$items($end, $list, $place), $items($start, $list, $place)];
            $staged = array_column(array_map(static fn (array $row): array => ['key' => $row['character'].'.'.$row[$place], 'item' => $row['item']], array_values(array_filter((array) ($entering['plan']['initial_state']['carried'][$list] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['from']['source'] ?? null) === 'first_frame' && ($row['from']['shot_id'] ?? null) === $shotId && ! in_array($row['character'].'|'.$row['item'], $ended, true)))), 'item', 'key');

            foreach (array_unique([...array_keys($was), ...array_keys($is)]) as $key) {
                if (! isset($was[$key]) && isset($is[$key]) && ($staged[$key] ?? null) === $is[$key]) {
                    continue;
                }

                if (($was[$key] ?? null) !== ($is[$key] ?? null)) {
                    $said[] = ($list === 'worn' ? 'đồ đeo' : 'vật cầm')." ở {$key} là ".json_encode($was[$key] ?? null).' ở cuối nhưng '.json_encode($is[$key] ?? null).' ở đầu.';
                }
            }
        }

        $targets = static fn (array $shot): array => [
            ...array_map(static fn (mixed $row): string => 'part:'.($row['part_id'] ?? ''), (array) ($shot['plan']['initial_state']['parts'] ?? [])),
            ...array_map(static fn (mixed $row): string => (string) ($row['id'] ?? ''), (array) ($shot['execution']['resources'] ?? [])),
            ...array_map(static fn (mixed $row): string => 'object:'.($row['id'] ?? ''), (array) ($shot['plan']['environment']['instance']['components'] ?? [])),
        ];
        $both = array_intersect($targets($leaving), $targets($entering));
        $marks = static fn (array $state): array => array_column(array_values(array_filter((array) ($state['carried']['surfaces'] ?? []), static fn (mixed $row): bool => is_array($row) && in_array($row['target'] ?? null, $both, true))), 'target', 'id');
        [$was, $is] = [$marks($end), $marks($start)];

        foreach (array_diff_key($was, $is) as $id => $target) {
            $said[] = "dấu {$id} trên {$target} có ở cuối nhưng không có ở đầu.";
        }

        foreach (array_diff_key($is, $was) as $id => $target) {
            $said[] = "dấu {$id} trên {$target} có ở đầu nhưng không có ở cuối.";
        }

        return $said;
    }

    /**
     * @param  array<string, mixed>  $end  Video3DShotService::continuityState() of the outgoing shot at the end of its used range
     * @param  array<string, mixed>  $start  Video3DShotService::continuityState() of the incoming shot at the start of its used range
     * @param  list<string>  $people  the people compared
     * @param  bool  $vehicle  whether the vehicle is compared
     * @param  array<string, mixed>  $tolerance  the continuity tolerance (Moto3DTolerances)
     * @return list<string> what differs beyond the tolerance: a person in one shot only, the place, heading and pose of a person; the place, heading, rolled distance and speed (continuity.speed_mps, when the tolerance release has it) of the vehicle
     */
    private static function stateGaps(array $end, array $start, array $people, bool $vehicle, array $tolerance): array
    {
        $byId = static fn (array $state): array => array_column(array_values(array_filter((array) $state['characters'], 'is_array')), null, 'id');
        $gap = static fn (mixed $p, mixed $q): float => sqrt(array_sum(array_map(static fn (int $i): float => ((float) ($p[$i] ?? 0) - (float) ($q[$i] ?? 0)) ** 2, [0, 1, 2])));
        $turn = static fn (mixed $a, mixed $b): float => abs(fmod(fmod((float) $a - (float) $b, 360.0) + 540.0, 360.0) - 180.0);
        [$was, $is] = [$byId($end), $byId($start)];
        $said = [];

        foreach ($people as $actor) {
            [$a, $b] = [$was[$actor] ?? null, $is[$actor] ?? null];

            if ($a === null || $b === null) {
                $said[] = "{$actor} chỉ có ở một trong hai shot.";

                continue;
            }

            if (($distance = $gap($a['position'], $b['position'])) > (float) $tolerance['position_m']) {
                $said[] = "vị trí {$actor} lệch ".round($distance, 4)." m, quá dung sai {$tolerance['position_m']} m.";
            }

            if (($angle = $turn($a['heading_deg'], $b['heading_deg'])) > (float) $tolerance['angle_deg']) {
                $said[] = "hướng {$actor} lệch ".round($angle, 2)."°, quá dung sai {$tolerance['angle_deg']}°.";
            }

            if (($a['pose'] ?? null) !== ($b['pose'] ?? null)) {
                $said[] = "tư thế {$actor} là ".json_encode($a['pose'] ?? null).' ở cuối nhưng '.json_encode($b['pose'] ?? null).' ở đầu: không khởi động lại tư thế qua ranh giới.';
            }
        }

        if (! $vehicle) {
            return $said;
        }

        if (($distance = $gap($end['vehicle']['position'] ?? null, $start['vehicle']['position'] ?? null)) > (float) $tolerance['position_m']) {
            $said[] = 'vị trí xe lệch '.round($distance, 4)." m, quá dung sai {$tolerance['position_m']} m.";
        }

        if (($angle = $turn($end['vehicle']['heading_deg'] ?? 0, $start['vehicle']['heading_deg'] ?? 0)) > (float) $tolerance['angle_deg']) {
            $said[] = 'hướng xe lệch '.round($angle, 2)."°, quá dung sai {$tolerance['angle_deg']}°.";
        }

        [$rolledEnd, $rolledStart] = [$end['vehicle']['distance_m'] ?? null, $start['vehicle']['distance_m'] ?? null];

        if (is_numeric($rolledEnd) && is_numeric($rolledStart) && abs((float) $rolledEnd - (float) $rolledStart) > (float) $tolerance['position_m']) {
            $said[] = "xe đã lăn {$rolledEnd} m ở cuối nhưng {$rolledStart} m ở đầu: góc bánh không được quay lại từ đầu qua ranh giới.";
        }

        [$speedEnd, $speedStart] = [$end['vehicle']['speed_mps'] ?? null, $start['vehicle']['speed_mps'] ?? null];

        if (is_numeric($speedEnd) && is_numeric($speedStart) && is_numeric($tolerance['speed_mps'] ?? null) && abs((float) $speedEnd - (float) $speedStart) > (float) $tolerance['speed_mps']) {
            $said[] = "xe chạy {$speedEnd} m/s ở cuối nhưng {$speedStart} m/s ở đầu (lệch ".round(abs((float) $speedEnd - (float) $speedStart), 4)." m/s, quá dung sai {$tolerance['speed_mps']} m/s): cắt cảnh không làm xe dừng lại, chạy nhanh lên hay nhảy thời gian.";
        }

        return $said;
    }

    /**
     * @param  array<string, mixed>  $before  the plan document of the outgoing shot
     * @param  array<string, mixed>  $after  the plan document of the incoming shot
     * @return array{kind: string, basis: string} the frame positions are compared in across the boundary (timeline-sequence.js transformBetween()): the world when both plans stand in the same set (the same location and, when both name one, the same environment fingerprint), else the frame of the vehicle each plan places
     */
    private static function transform(array $before, array $after): array
    {
        $a = (array) ($before['sources'] ?? []);
        $b = (array) ($after['sources'] ?? []);
        $same = is_string($a['location_id'] ?? null) && ($a['location_id'] ?? null) === ($b['location_id'] ?? null)
            && (($a['environment_fingerprint'] ?? null) === null || ($b['environment_fingerprint'] ?? null) === null || $a['environment_fingerprint'] === $b['environment_fingerprint']);

        return $same
            ? ['kind' => 'identity', 'basis' => 'cùng bối cảnh '.$a['location_id'].': so trong hệ toạ độ thế giới']
            : ['kind' => 'vehicle', 'basis' => 'bối cảnh '.json_encode($a['location_id'] ?? null).' và '.json_encode($b['location_id'] ?? null).' khác nhau: so trong hệ toạ độ của xe mỗi kế hoạch đặt'];
    }

    /**
     * @return ?array<string, mixed> the stored reference of that key as references() lists it — a stream-copy reference of concat() or a composition of compose(); null when the key is not one, its metadata is not of this project or its file is gone or of another size
     */
    private function stored(string $projectId, string $key, ?string $currentKey): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $key) !== 1) {
            return null;
        }

        $directory = $this->directory($projectId).DIRECTORY_SEPARATOR.$key;
        $manifest = is_file($directory.DIRECTORY_SEPARATOR.self::MANIFEST) ? json_decode((string) file_get_contents($directory.DIRECTORY_SEPARATOR.self::MANIFEST), true) : null;
        $video = $directory.DIRECTORY_SEPARATOR.self::VIDEO;

        if (! is_array($manifest) || ! in_array($manifest['format'] ?? null, [self::REFERENCE_FORMAT, self::FILM_FORMAT], true) || ($manifest['project_id'] ?? null) !== $projectId || ($manifest['key'] ?? null) !== $key
            || ! is_file($video) || filesize($video) !== ($manifest['file']['bytes'] ?? null)) {
            return null;
        }

        if (self::storedSeekCheckProblem($directory, $manifest) !== null) {
            return null;
        }

        return self::describe($manifest, $currentKey);
    }

    /**
     * Keeps seek-check.json of a render of the frames whose seek check passed beside the stored film.
     *
     * @param  string  $work  the working folder of the run
     * @param  string  $directory  the folder the film is stored in
     * @param  array<string, mixed>  $seekCheck  the seek_check of renderSequence(), with the name, sha256 and size of the file once it passed
     * @return ?string why the film may not be stored: the file of a passed check is missing from the run, cannot be copied, or the copy is not that file; null when it is kept or the check did not pass
     */
    public static function keepSeekCheck(string $work, string $directory, array $seekCheck): ?string
    {
        if (($seekCheck['status'] ?? null) !== 'passed') {
            return null;
        }

        $source = $work.DIRECTORY_SEPARATOR.Moto3DExportRunner::SEEK_CHECK_FILE;
        $target = $directory.DIRECTORY_SEPARATOR.Moto3DExportRunner::SEEK_CHECK_FILE;
        $expected = (string) ($seekCheck['file']['sha256'] ?? '');

        if (! is_file($source)) {
            return 'Kiểm tua của '.self::LABEL.' đạt nhưng thư mục làm việc thiếu '.Moto3DExportRunner::SEEK_CHECK_FILE.' — không lưu được bằng chứng kiểm.';
        }

        if (! @copy($source, $target)) {
            return 'Không lưu được '.Moto3DExportRunner::SEEK_CHECK_FILE.' của '.self::LABEL.' vào thư mục 3D của dự án.';
        }

        if ($expected === '' || ! hash_equals($expected, (string) hash_file('sha256', $target))) {
            @unlink($target);

            return Moto3DExportRunner::SEEK_CHECK_FILE.' chép vào thư mục 3D của dự án không khớp file của lượt dựng '.self::LABEL.'.';
        }

        return null;
    }

    /**
     * @param  string  $directory  the folder of a stored composition
     * @param  array<string, mixed>  $manifest  its manifest
     * @return ?string why a stored composition whose seek check passed may not be served again: the seek-check.json its manifest names is gone or holds another content; null when it is there or the composition carries no passed check of its own
     */
    public static function storedSeekCheckProblem(string $directory, array $manifest): ?string
    {
        $seekCheck = is_array($manifest['seek_check'] ?? null) ? $manifest['seek_check'] : [];

        if (($seekCheck['status'] ?? null) !== 'passed') {
            return null;
        }

        $file = $directory.DIRECTORY_SEPARATOR.Moto3DExportRunner::SEEK_CHECK_FILE;
        $expected = (string) ($seekCheck['file']['sha256'] ?? '');

        if (! is_file($file)) {
            return 'thiếu '.Moto3DExportRunner::SEEK_CHECK_FILE.'.';
        }

        if ($expected === '' || ! hash_equals($expected, (string) hash_file('sha256', $file))) {
            return Moto3DExportRunner::SEEK_CHECK_FILE.' không khớp hash manifest ghi.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $manifest  the metadata kept beside a reference
     * @return array<string, mixed> the reference as references() lists it; method is stream_copy for a reference of concat(), and the method of compose() for a composition
     */
    private static function describe(array $manifest, ?string $currentKey): array
    {
        $file = (array) $manifest['file'];

        return [
            'key' => (string) $manifest['key'],
            'label' => self::LABEL,
            'format' => (string) $manifest['format'],
            'method' => is_string($manifest['method'] ?? null) && ($manifest['format'] ?? null) === self::FILM_FORMAT ? $manifest['method'] : self::METHOD_STREAM_COPY,
            'composer' => is_string($manifest['composer'] ?? null) ? $manifest['composer'] : null,
            'sha256' => (string) ($file['sha256'] ?? ''),
            'bytes' => (int) ($file['bytes'] ?? 0),
            'duration_ms' => (int) ($file['duration_ms'] ?? 0),
            'frames' => (int) ($file['frames'] ?? 0),
            'width' => (int) ($file['width'] ?? 0),
            'height' => (int) ($file['height'] ?? 0),
            'fps' => (int) ($file['fps'] ?? 0),
            'shots' => count((array) ($manifest['shots'] ?? [])),
            'shot_ids' => array_values(array_map('strval', array_column((array) ($manifest['shots'] ?? []), 'shot_id'))),
            'created_at' => is_string($manifest['created_at'] ?? null) ? $manifest['created_at'] : null,
            'created_by' => is_string($manifest['created_by'] ?? null) ? $manifest['created_by'] : null,
            'current' => $currentKey !== null && $currentKey === $manifest['key'],
        ];
    }

    /**
     * @return string the directory of the whole-timeline references of a project: <video_artifacts>/projects/<project>/3d/timeline
     */
    private function directory(string $projectId): string
    {
        return $this->storage->disk((string) config('video.moto3d.disk'))->path((string) config('video.moto3d.work_dir').'/'.$projectId.'/3d/'.self::DIRECTORY);
    }

    /** @return ?int a whole number of milliseconds as a source gives it, null for anything else */
    private static function ms(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_float($value) && floor($value) === $value ? (int) $value : null);
    }

    /** @return array{code: string, subject: string, message: string} */
    private static function problem(string $code, string $subject, string $message): array
    {
        return ['code' => $code, 'subject' => $subject, 'message' => $message];
    }
}
