<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoArtifact;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Services\Video\LocationSourceService;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\PartsDetailService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\SceneSourceService;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Script\StructureChecked;
use App\Video\Superyacht\Spec\ResolvedPhase;
use App\Video\Shots\ShotWorkflow;
use RuntimeException;

final class MotoShots implements ReleaseBound, ShotWorkflow, StructureChecked
{
    use ChecksJsonStructure {
        schemaViolations as private structureViolations;
    }

    /**
     * The schema check of a shot plan: an answer of MotoShots 8.0.x is held to the whole schema its run pinned — every
     * type, field, const and enum — on the answer decoded as objects, so {} and [] stay apart; an answer of every
     * other contract to the structure of its schemas (ChecksJsonStructure). A schema the validator cannot build or run
     * is a fault of the check (StructureChecked::CONFIG_FAULT), never of the answer.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    public function schemaViolations(object $decoded, ResolvedPhase $bundle, string $projectId): array
    {
        $schemas = $this->answerSchemas($bundle);

        if (preg_match('/^moto\/MotoShots@8\.0\.\d+$/', (string) ($schemas[0]['label'] ?? '')) !== 1) {
            return $this->structureViolations($decoded, $bundle, $projectId);
        }

        try {
            $errors = PhaseOneEvidence::schemaErrors($decoded, $schemas);
        } catch (\Throwable $e) {
            $fault = MotoContract::structureFault($e, $schemas) ?? 'Bộ kiểm schema không chạy được trên schema đã ghim ('.implode(', ', array_column($schemas, 'label')).'): '.$e->getMessage().' — lỗi cấu hình bộ kiểm, không phải lỗi câu trả lời AI.';

            return [['code' => StructureChecked::CONFIG_FAULT, 'path' => '', 'message' => $fault]];
        }

        return array_map(static fn (string $error): array => ['code' => 'SCHEMA', 'path' => '', 'message' => $error], $errors);
    }

    /** @var bool whether the project plans shots of a fixed length from events, each with its action timeline and camera path */
    private bool $eventful = false;

    /** @var array<string, mixed> what the release of the bound project adds to the check of a shot plan, pinned in the context of each run made under it */
    private array $releasePolicy = [];

    /** @var bool whether the release designs seven stages with checkpoints, so each shot pins the checkpoints its first and last frame show */
    private bool $checkpointed = false;

    public function bind(VideoProject $project): void
    {
        $this->eventful = MotoPipelineRelease::cinematic($project);
        $this->checkpointed = $this->eventful && MotoPipelineRelease::checkpointed($project);
        $this->releasePolicy = MotoPipelineRelease::policy($project, 'shots');
        $law = MotoPipelineRelease::policy($project, 'scenes')['work_tracking_version'] ?? null;
        $this->law = is_string($law) ? $law : null;
        $film = $this->eventful ? MotoPipelineRelease::filmLimits($project) : null;
        $this->shotLimits = $film === null ? null : ['events' => $film['shot_events_max'], 'people' => $film['shot_people_max']];
        $this->dossier = $this->eventful && MotoPipelineRelease::dossier($project);
        $this->setDesign = $this->dossier && MotoPipelineRelease::setDesign($project);
        $staging = MotoPipelineRelease::policy($project, 'scenes')['staging_version'] ?? null;
        $this->staging = is_string($staging) ? $staging : null;
        $this->film = $this->eventful && MotoPipelineRelease::filmShots($project);
        $this->compact = $this->film && MotoPipelineRelease::compactShots($project);
        $this->camera = $this->film && MotoPipelineRelease::cameraShots($project);
        $this->cells = $this->camera && MotoPipelineRelease::cellShots($project);
        $this->release = MotoPipelineRelease::of($project);
    }

    /** @var bool whether the model answers a new run of the release from moto-shots-input-v17 with its camera typed and held to the camera catalog the release pins — as moto-shots-v6, or as moto-shots-v8 when $cells; a stored run is read by the format its own context pinned */
    private bool $camera = false;

    /** @var bool whether the model answers a new run of the release as moto-shots-v8, the typed camera written as enums and string cells that PHP reads back to the camera of moto-shots-v6 (moto-shots-compact-codec-v4); a stored run is read by the format its own context pinned */
    private bool $cells = false;

    /** @var bool whether the release plans the shots of an approved moto-scenes-v4 handoff (moto-shots-v4, or moto-shots-v5 converted to its structure) */
    private bool $film = false;

    /** @var bool whether the model answers a new run of the release as moto-shots-v5 from moto-shots-input-v16; a stored run is read by the format its own context pinned, whatever the release names now */
    private bool $compact = false;

    /** @var string the release the bound project pinned */
    private string $release = '';

    /** @var ?string the staging contract the release of the bound project names for its scenes (MotoScenes::STAGING): the shot step is then handed the pace of each scene and the emotion it opens and ends on; null for a release that names none */
    private ?string $staging = null;

    /** @var bool whether the release plans its places as a set design dossier (moto-locations-v4), whose architecture, objects, plate cameras, lighting plans, set states and continuity the shot step is handed */
    private bool $setDesign = false;

    /** @var bool whether the release plans its places as a location dossier (moto-locations-v3), whose zones, access routes, connections and plate conditions the shot step is handed */
    private bool $dossier = false;

    /** @var ?array{events: int, people: int} the most different events one shot plays and the most different people it shows under the film limits of the release (MotoPipelineRelease::filmLimits), sent as film.shot_limits and pinned with each run; null for a release that sets none */
    private ?array $shotLimits = null;

    /** @var ?string the law the release of the bound project follows the work of its scene plans under; null for a release that names none */
    private ?string $law = null;

    /** @var int the elevation in degrees from which a plan view answers better than a side angle */
    private const PLAN_ELEVATION = 60;

    /** @var array<string, ?string> for each MotoShots major.minor version, the timing a run of it pins: none before 1.2, where the model writes every screen time; MotoShotsCheck::TIMING from 1.2, where code sets whole and closing parts and the shot */
    private const TIMINGS = ['1.0' => null, '1.1' => null, '1.2' => MotoShotsCheck::TIMING, '1.3' => MotoShotsCheck::TIMING, '2.0' => MotoShotsCheck::TIMING_FIXED, '2.1' => MotoShotsCheck::TIMING_FIXED, '2.2' => MotoShotsCheck::TIMING_FIXED, '2.3' => MotoShotsCheck::TIMING_FIXED, '3.0' => MotoShotsCheck::TIMING_FIXED];

    public function __construct(
        private readonly SceneSourceService $scenes,
        private readonly ScriptSourceService $scripts,
        private readonly LocationSourceService $locations,
        private readonly ModelSheetService $sheets,
        private readonly PartsDetailService $references,
    ) {}

    public function format(): string
    {
        return match (true) {
            $this->cells => MotoContract::SHOTS_FORMAT_V8,
            $this->camera => MotoContract::SHOTS_FORMAT_V6,
            $this->compact => MotoContract::SHOTS_FORMAT_V5,
            $this->film => MotoContract::SHOTS_FORMAT_V4,
            $this->checkpointed => MotoContract::SHOTS_FORMAT_V3,
            $this->eventful => MotoContract::SHOTS_FORMAT_V2,
            default => MotoContract::SHOTS_FORMAT,
        };
    }

    /** @return string the check a new run is told by: a film shot plan is checked by MotoShotsFilmCheck, every other new run pins the continuity reference policy (inputs()) */
    public function checkVersion(): string
    {
        return $this->film ? MotoShotsFilmCheck::VERSION : MotoShotsCheck::VERSION_CONTINUITY;
    }

    /** @return string the plan a new run is told by: a film shot plan is handed on by MotoShotFilmPlanner — as moto-shots-handoff-v2 when its camera is typed — every other new run pins the continuity reference policy (inputs()) */
    public function plannerVersion(): string
    {
        return match (true) {
            $this->camera => MotoShotFilmPlanner::VERSION_CAMERA,
            $this->film => MotoShotFilmPlanner::VERSION,
            default => MotoShotPlanner::VERSION_CONTINUITY,
        };
    }

    public function inputsVersion(): string
    {
        return match (true) {
            $this->camera => MotoContract::SHOTS_INPUT_V17,
            $this->compact => MotoContract::SHOTS_INPUT_V16,
            $this->film => MotoContract::SHOTS_INPUT_V15,
            ! $this->eventful => MotoContract::SHOTS_INPUT,
            $this->staging !== null && $this->setDesign && $this->shotLimits !== null => MotoContract::SHOTS_INPUT_V14,
            $this->setDesign && $this->shotLimits !== null => MotoContract::SHOTS_INPUT_V13,
            $this->dossier && $this->shotLimits !== null => MotoContract::SHOTS_INPUT_V12,
            $this->checkpointed && $this->shotLimits !== null => MotoContract::SHOTS_INPUT_V11,
            $this->checkpointed => MotoContract::SHOTS_INPUT_V10,
            ($this->releasePolicy['shot_editing_policy'] ?? null) === MotoShotsCheck::COVERAGE => MotoContract::SHOTS_INPUT_V9,
            $this->law !== null => MotoContract::SHOTS_INPUT_V8,
            isset($this->releasePolicy['shot_editing_policy']) => MotoContract::SHOTS_INPUT_V6,
            default => MotoContract::SHOTS_INPUT_V5,
        };
    }

    public function settings(): array
    {
        $config = (array) config('video.moto.shots');

        return [
            'execution' => (string) $config['execution'],
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'max_tokens' => (int) $config['max_tokens'],
            'timeout_seconds' => (int) $config['timeout_seconds'],
            'schema_heading' => (string) $config['schema_heading'],
        ];
    }

    public function inputs(VideoProject $project, string $prompt): array
    {
        if (! $this->cells) {
            throw new RuntimeException('Release của dự án không lập shot theo '.MotoContract::SHOTS_INPUT_V17.' / '.MotoContract::SHOTS_FORMAT_V8.' — định dạng kế hoạch shot cũ thuộc luồng đã gỡ; dữ liệu cũ giữ nguyên, không lập kế hoạch shot mới theo định dạng đó.');
        }

        return $this->filmInputs($project);
    }

    /**
     * @return array{payload: array<string, mixed>, source: array{scenes: array<string, mixed>, operations: array{version: string, sha256: string}, film_profile: array{id: string, fps: int, hash: string}}, context: array<string, mixed>} the input of a film shot plan (moto-shots-input-v15, MotoShotFilmInput::build()): the approved scene selection read through approvedHandoff(), and through the sources its run pinned — the script, the design and the location text, each held to the pin — the operation catalog its context keeps, and the frames per second of the output profile. The run pins the scene token, the catalog version and hash and the output profile; the input itself is kept in the context, so the run is checked and planned again from what it was sent
     *
     * @throws RuntimeException when any of them is missing, of another format or no longer the one the scene run pinned: no run, no model call
     */
    private function filmInputs(VideoProject $project): array
    {
        $projectId = (string) $project->id;

        if ((MotoPipelineRelease::policy($project, 'shots')['input_format'] ?? null) !== $this->inputsVersion()) {
            throw new RuntimeException('Bản phát hành '.$this->release.' không khai đầu vào '.$this->inputsVersion().' cho kế hoạch shot '.$this->format().' — không gọi model.');
        }

        $scenes = $this->scenes->approvedHandoff($projectId);
        $handoff = (array) $scenes['plan'];

        if (($scenes['document']['format'] ?? null) !== MotoContract::SCENES_FORMAT_V4 || ($handoff['version'] ?? null) !== MotoScenePlanner::FILM_VERSION) {
            throw new RuntimeException('Bản dàn dựng đã duyệt không theo định dạng '.MotoContract::SCENES_FORMAT_V4.' — kế hoạch shot '.MotoContract::SHOTS_FORMAT_V4.' chỉ lập từ bản dàn dựng phim theo thao tác; không gọi model.');
        }

        $stage = VideoPlanningStage::query()->whereKey($scenes['stage_id'])->where('project_id', $projectId)->firstOrFail();
        $meta = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $sceneSource = (array) ($meta['source'] ?? []);
        $sceneContext = (array) ($meta['context'] ?? []);
        $script = $this->scripts->approvedForScenes($projectId);

        if ($script['token'] != ($sceneSource['script'] ?? null) || ($script['answer']['format'] ?? null) !== MotoContract::SCRIPT_FORMAT_V4) {
            throw new RuntimeException('Kịch bản đang chọn không phải kịch bản '.MotoContract::SCRIPT_FORMAT_V4.' mà bản dàn dựng đã duyệt ghim — không lập shot, không gọi model.');
        }

        $design = app(MotoScenes::class)->filmDesign($projectId, (array) (PlanningStageStore::metadataOf(is_array($script['stage']->input_json) ? $script['stage']->input_json : null)['source'] ?? []));

        if ($design['pin'] != ($sceneSource['design'] ?? null)) {
            throw new RuntimeException('Bản thiết kế mà kịch bản ghim không phải bản mà bản dàn dựng đã duyệt ghim — không lập shot, không gọi model.');
        }

        $text = $this->locations->approvedText($projectId);
        $document = (array) $text['evaluation']['document'];

        if ((string) $text['stage']->id !== (string) ($sceneSource['locations']['stage_id'] ?? '') || (string) $text['evaluation']['content_hash'] !== (string) ($sceneSource['locations']['content_hash'] ?? '') || ! in_array(MotoContract::locationFamily($document['format'] ?? null), ['compact', 'layout'], true)) {
            throw new RuntimeException('Chữ của bộ địa điểm đang dùng không phải bản '.MotoContract::LOCATIONS_FORMAT_V6.', '.MotoContract::LOCATIONS_FORMAT_V7.' hoặc '.MotoContract::LOCATIONS_FORMAT_V8.' mà bản dàn dựng đã duyệt ghim — không lập shot, không gọi model.');
        }

        try {
            $locations = MotoLocationPlanner::read($document, $text['evaluation']['derived']['frame'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Không đọc được chữ của bộ địa điểm đang dùng: '.$e->getMessage().' — không gọi model.');
        }

        $operations = (array) ($sceneSource['operations'] ?? []);
        $catalog = (array) ($sceneContext['operations'] ?? []);
        $release = MotoPipelineRelease::sceneOperations($project);

        if (! is_string($operations['version'] ?? null) || ! is_string($operations['sha256'] ?? null) || ($catalog['version'] ?? null) !== $operations['version']
            || (hash_equals($release['sha256'], $operations['sha256']) && $release['content'] != $catalog)) {
            throw new RuntimeException('Catalog operation trong ngữ cảnh bản dàn dựng đã duyệt không khớp phiên bản và hash nó ghim — không lập shot, không gọi model.');
        }

        $scenePayload = json_decode((string) app(PlanningStageStore::class)->payloadOf($stage), true);
        $aspectRatio = is_array($scenePayload) ? ($scenePayload['variables']['aspect_ratio'] ?? null) : null;
        $profile = $this->filmProfile($projectId);
        $film = ['aspect_ratio' => is_string($aspectRatio) ? $aspectRatio : '', 'fps' => $profile['fps']];
        $shotsMax = (int) (MotoPipelineRelease::policy($project, 'shots')['shots_max'] ?? 0);
        $cameraCatalog = $this->camera ? MotoPipelineRelease::cameraCatalog($project) : null;
        $built = match (true) {
            $cameraCatalog !== null => MotoShotFilmInput::buildCamera($handoff, $sceneContext, (array) ($script['answer']['data'] ?? []), $design['data'], $locations, $film, $shotsMax, $cameraCatalog['content']),
            $this->compact => MotoShotFilmInput::buildCompact($handoff, $sceneContext, (array) ($script['answer']['data'] ?? []), $design['data'], $locations, $film, $shotsMax),
            default => MotoShotFilmInput::build($handoff, $sceneContext, (array) ($script['answer']['data'] ?? []), $design['data'], $locations, $film),
        };
        $pins = ['operations' => ['version' => $operations['version'], 'sha256' => $operations['sha256']], 'film_profile' => $profile];

        return [
            'payload' => $built['payload'],
            'source' => ['scenes' => $scenes['token']] + $pins,
            // Only a set with floor plans has the group; a run of any other set keeps the context it always had.
            'context' => $built['context'] + (isset($text['selection']['text'][MotoLocationLayout::KEY]) ? [MotoLocationLayout::KEY => $text['selection']['text'][MotoLocationLayout::KEY]] : []) + [
                'format' => $this->format(),
                'release' => $this->release,
                'input_format' => $this->inputsVersion(),
                'check_version' => MotoShotsFilmCheck::VERSION,
                'planner_version' => $this->plannerVersion(),
                'shots_max' => $shotsMax,
                'sources' => ['scenes' => $scenes['token'], 'script' => $sceneSource['script'], 'design' => $sceneSource['design'], 'locations' => $sceneSource['locations'], 'scene_stage_id' => (string) $scenes['stage_id'], 'scene_content_hash' => (string) $scenes['token']['content_hash'], 'scene_handoff_version' => MotoScenePlanner::FILM_VERSION] + $pins
                    + ($cameraCatalog === null ? [] : ['camera_catalog' => MotoCameraCatalog::pin($cameraCatalog['content']) + ['file' => $cameraCatalog['file'], 'file_sha256' => $cameraCatalog['sha256']]]),
            ] + ($this->compact || $this->camera ? [
                'wire_format' => $this->format(),
                'canonical_format' => $this->camera ? MotoContract::SHOTS_CANONICAL_V1 : MotoContract::SHOTS_FORMAT_V4,
                'codec_version' => match (true) {
                    $this->cells => MotoShotsCameraCodec::CELLS_VERSION,
                    $this->camera => MotoShotsCameraCodec::VERSION,
                    default => MotoShotsCompactCodec::VERSION,
                },
                'schedule_check_version' => MotoShotsScheduleCheck::VERSION,
                'frame_policy_version' => MotoShotFilmPlanner::FRAME_POLICY,
                'frame_state_version' => MotoShotFilmPlanner::FRAME_STATE,
            ] : []) + ($cameraCatalog === null ? [] : [
                'camera_catalog' => $cameraCatalog['content'],
                'camera_check_version' => MotoShotsCameraCheck::VERSION,
                'frame_resolver_version' => MotoShotFrameResolver::VERSION,
            ]),
        ];
    }

    /**
     * @return array{id: string, fps: int, hash: string} the output profile the film policy of the project names: its id, frames per second and hash
     *
     * @throws RuntimeException when the film policy or its profile cannot be read: no shot plan is written whose frames cannot be counted
     */
    private function filmProfile(string $projectId): array
    {
        try {
            $profile = (array) app(\App\Services\Video\MotoFilmPlanService::class)->contract($projectId)['profile'];
        } catch (RuntimeException $e) {
            throw new RuntimeException('Chưa đọc được chính sách phim Phase 11 để biết số khung hình mỗi giây — không lập shot: '.$e->getMessage(), 0, $e);
        }

        if (! is_string($profile['id'] ?? null) || ! is_int($profile['fps'] ?? null) || $profile['fps'] < 1 || ! is_string($profile['hash'] ?? null)) {
            throw new RuntimeException('Chính sách phim Phase 11 không có id, fps và hash của profile đầu ra — không lập shot, không gọi model.');
        }

        return ['id' => $profile['id'], 'fps' => $profile['fps'], 'hash' => $profile['hash']];
    }

    /**
     * @param  int  $fps  frames per second
     * @return int the fewest whole milliseconds that are a whole number of frames
     */
    public static function frameStepMs(int $fps): int
    {
        $a = 1000;
        $b = $fps;

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return intdiv(1000, $a);
    }

    public function contextProblem(array $context, string $contract): ?string
    {
        $name = explode('#', $contract)[0];

        if (isset($context[MotoLocationLayout::KEY]) && ! MotoLocationLayout::whole($context[MotoLocationLayout::KEY])) {
            return 'nhóm mặt bằng 3D ghim trong ngữ cảnh của lượt này không còn nguyên vẹn';
        }

        if (preg_match('/^moto\/MotoShots@4\.0\.\d+$/', $name) === 1) {
            return ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V4 && ! array_key_exists('timing', $context) ? null : "ngữ cảnh kiểm không phải ngữ cảnh {$name} của kế hoạch shot ".MotoContract::SHOTS_FORMAT_V4;
        }

        if (preg_match('/^moto\/MotoShots@5\.0\.\d+$/', $name) === 1) {
            return ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V5 && ($context['codec_version'] ?? null) === MotoShotsCompactCodec::VERSION && ($context['schedule_check_version'] ?? null) === MotoShotsScheduleCheck::VERSION && ! array_key_exists('timing', $context)
                ? null
                : "ngữ cảnh kiểm không phải ngữ cảnh {$name} của kế hoạch shot ".MotoContract::SHOTS_FORMAT_V5.' với codec '.MotoShotsCompactCodec::VERSION.' và bộ kiểm lịch '.MotoShotsScheduleCheck::VERSION;
        }

        if (preg_match('/^moto\/MotoShots@6\.0\.\d+$/', $name) === 1) {
            return ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V6 && ($context['codec_version'] ?? null) === MotoShotsCameraCodec::VERSION && ($context['schedule_check_version'] ?? null) === MotoShotsScheduleCheck::VERSION
                && ($context['camera_check_version'] ?? null) === MotoShotsCameraCheck::VERSION && is_array($context['camera_catalog'] ?? null) && MotoCameraCatalog::problems($context['camera_catalog']) === [] && ! array_key_exists('timing', $context)
                ? null
                : "ngữ cảnh kiểm không phải ngữ cảnh {$name} của kế hoạch shot ".MotoContract::SHOTS_FORMAT_V6.' với codec '.MotoShotsCameraCodec::VERSION.', bộ kiểm lịch '.MotoShotsScheduleCheck::VERSION.', bộ kiểm camera '.MotoShotsCameraCheck::VERSION.' và catalog camera '.MotoCameraCatalog::FORMAT.' đã ghim';
        }

        if (preg_match('/^moto\/MotoShots@8\.0\.\d+$/', $name) === 1) {
            return ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V8 && ($context['codec_version'] ?? null) === MotoShotsCameraCodec::CELLS_VERSION && ($context['schedule_check_version'] ?? null) === MotoShotsScheduleCheck::VERSION
                && ($context['camera_check_version'] ?? null) === MotoShotsCameraCheck::VERSION && is_array($context['camera_catalog'] ?? null) && MotoCameraCatalog::problems($context['camera_catalog']) === [] && ! array_key_exists('timing', $context)
                ? null
                : "ngữ cảnh kiểm không phải ngữ cảnh {$name} của kế hoạch shot ".MotoContract::SHOTS_FORMAT_V8.' với codec '.MotoShotsCameraCodec::CELLS_VERSION.', bộ kiểm lịch '.MotoShotsScheduleCheck::VERSION.', bộ kiểm camera '.MotoShotsCameraCheck::VERSION.' và catalog camera '.MotoCameraCatalog::FORMAT.' đã ghim';
        }

        if (in_array($context['format'] ?? null, [MotoContract::SHOTS_FORMAT_V4, MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true)) {
            return 'ngữ cảnh kiểm của kế hoạch shot '.$context['format']." không khớp hợp đồng {$name}";
        }

        if (preg_match('/^moto\/MotoShots@(\d+\.\d+)\.\d+$/', $name, $match) !== 1 || ! array_key_exists($match[1], self::TIMINGS)) {
            return "hợp đồng {$name} không phải bản MotoShots mà code biết";
        }

        $pinned = $context['timing'] ?? null;
        $expected = self::TIMINGS[$match[1]];

        return $pinned === $expected ? null : 'ngữ cảnh kiểm ghim timing '.json_encode($pinned)." nhưng hợp đồng {$name} cần ".json_encode($expected);
    }

    public function sourceProblem(string $projectId, array $source): ?string
    {
        if (isset($source['film_profile'])) {
            try {
                $current = $this->scenes->approvedHandoff($projectId);
                $profile = $this->filmProfile($projectId);
            } catch (RuntimeException $e) {
                return 'Bản dàn dựng hoặc chính sách phim: '.$e->getMessage();
            }

            if ($current['token'] != ($source['scenes'] ?? null)) {
                return 'Bản dàn dựng đã duyệt hoặc nguồn của nó đã đổi so với lúc lập kế hoạch shot này.';
            }

            return $profile == $source['film_profile'] ? null : 'Profile đầu ra của phim (fps) đã đổi so với lúc lập kế hoạch shot này — khung hình đã tính không còn đúng.';
        }

        try {
            $current = $this->scenes->approvedSource($projectId);
        } catch (RuntimeException $e) {
            return 'Bản chia scene: '.$e->getMessage();
        }

        return $current['token'] == ($source['scenes'] ?? null) ? null : 'Bản chia scene đã duyệt hoặc nguồn của nó đã đổi so với lúc lập kế hoạch shot này.';
    }

    public function check(?array $response, array $context, array $schema): array
    {
        return match ($context['format'] ?? null) {
            MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8 => self::compactCheck($response, $context, $schema),
            MotoContract::SHOTS_FORMAT_V4 => MotoShotsFilmCheck::evaluate($response, $context, $schema),
            default => MotoShotsCheck::evaluate($response, $context, $schema),
        };
    }

    public function derive(array $document, array $context): array
    {
        if (in_array($context['format'] ?? null, [MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true)) {
            $read = self::canonicalOf($document, $context);

            if ($read['canonical'] === null) {
                throw new RuntimeException('Câu trả lời '.$context['format'].' không chuyển được sang cấu trúc shot nội bộ — không dựng bàn giao từ lịch sai.');
            }

            return MotoShotFilmPlanner::plan($read['canonical'], $context);
        }

        return ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V4
            ? MotoShotFilmPlanner::plan($document, $context)
            : MotoShotPlanner::plan($document, $context);
    }

    /**
     * The path of an answer of moto-shots-v5, moto-shots-v6 or moto-shots-v8 after its schema: the rows are decoded
     * strictly — by the format and the camera catalog the run pinned, never the format the answer names — the
     * schedule is checked, and only then is the answer converted — to the shot structure of moto-shots-v4, or to
     * moto-shots-canonical-v1 for a run that pinned a camera catalog. The answer itself is never changed.
     *
     * @param  array<string, mixed>  $document  the answer as the provider sent it
     * @param  array<string, mixed>  $context  the check context the run pinned
     * @return array{canonical: ?array<string, mixed>, errors: list<array<string, string>>} the converted plan, or null with every error of the decoder or of the schedule check
     *
     * @throws \InvalidArgumentException when a moto-shots-v8 run pinned no camera catalog the codec reads by: a fault of the run, not of the answer
     */
    public static function canonicalOf(array $document, array $context): array
    {
        $typed = isset($context['camera_catalog']);
        $wire = ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V8 ? MotoContract::SHOTS_FORMAT_V8 : MotoContract::SHOTS_FORMAT_V6;
        $decoded = $typed ? MotoShotsCameraCodec::decode($document, $wire, (array) $context['camera_catalog']) : MotoShotsCompactCodec::decode($document);

        if ($decoded['data'] === null) {
            return ['canonical' => null, 'errors' => $decoded['errors']];
        }

        $input = (array) ($context['input'] ?? []);
        $checked = MotoShotsScheduleCheck::evaluate($decoded['data'], $input);

        if ($checked['schedule'] === null) {
            return ['canonical' => null, 'errors' => $checked['errors']];
        }

        return ['canonical' => $typed
            ? MotoShotsCameraCodec::canonical($document, $decoded['data'], $checked['schedule'], $input)
            : MotoShotsCompactCodec::canonical($document, $decoded['data'], $checked['schedule'], $input), 'errors' => []];
    }

    /**
     * What an answer the strict path refused can be told without calling a model again, and the copy a person may
     * check: the evidence paths the input does not hold, read from the answer whatever its schedule; the cut of a shot
     * that opens a scene put back to [["",""]] when the order of the shots holds, the shots run through every scene of
     * the source once and in the order of the source — so the shot before it belongs to the scene just before — the
     * source holds the transition of that scene and the kind the answer wrote is the kind of the source; and, only once
     * the copy converts, an evidence path of exactly IN:actions.<id> rewritten to IN:scene_plan.actions.<id> when the
     * input holds that one action and the converted shot plays it. The answer is read by canonicalOf() first, and the
     * source is checked by id (MotoShotsScheduleCheck::sourceErrors()) before any record of it is looked up by id —
     * also when the decoder stopped before the schedule check read the source. A source whose records share an id or
     * lack one gives its errors beside those of the answer, the evidence paths the answer cites that the input does not
     * hold, and nothing else: no cut, no path and no copy is proposed from it. Every copy is read by canonicalOf(), the
     * answer is never changed, nothing is stored, and a fault that fits none of these stays a fault with why.
     *
     * @param  array<string, mixed>  $document  the answer as the provider sent it
     * @param  array<string, mixed>  $context  the check context the run pinned
     * @return array{errors: list<array<string, mixed>>, missing_evidence: list<array{shot: string, path: string, ref: string}>, changes: list<array{kind: string, shot: string, path: string, from: mixed, to: mixed, basis: string}>, unresolved: list<array{shot: string, path: string, actual: string, reason: string}>, candidate: ?array<string, mixed>, candidate_errors: list<array<string, mixed>>} the errors canonicalOf() gives for the answer (with the errors of the source when the decoder stopped before reading it), the evidence paths missing from the input, the changes proposed, the faults left as they are, the copy with the changes — null when none is proposed or the source cannot be read by id — and the errors canonicalOf() gives for that copy
     *
     * @throws \InvalidArgumentException when a moto-shots-v8 run pinned no camera catalog the codec reads by
     */
    public static function candidateOf(array $document, array $context): array
    {
        $input = (array) ($context['input'] ?? []);
        $read = self::canonicalOf($document, $context);
        $rows = array_values(array_filter((array) ($document['data']['shots'] ?? []), 'is_array'));
        $listed = array_is_list((array) ($document['data']['shots'] ?? [])) && count($rows) === count((array) ($document['data']['shots'] ?? []));
        $missing = [];

        foreach ($listed ? $rows : [] as $i => $shot) {
            foreach ((array) ($shot['evidence_refs'] ?? []) as $j => $ref) {
                if (is_string($ref) && MotoShotFilmInput::evidence($input, $ref) === null) {
                    $missing[] = ['shot' => is_string($shot['id'] ?? null) ? $shot['id'] : '', 'path' => "data.shots.{$i}.evidence_refs.{$j}", 'ref' => $ref];
                }
            }
        }

        $sourceErrors = MotoShotsScheduleCheck::sourceErrors($input);

        if ($sourceErrors !== []) {
            $told = array_map(static fn (array $error): string => $error['code'].'|'.$error['path'].'|'.$error['subject'], $read['errors']);
            $unread = array_values(array_filter($sourceErrors, static fn (array $error): bool => ! in_array($error['code'].'|'.$error['path'].'|'.$error['subject'], $told, true)));

            return ['errors' => [...$read['errors'], ...$unread], 'missing_evidence' => $missing, 'changes' => [], 'unresolved' => [], 'candidate' => null, 'candidate_errors' => []];
        }

        $scenes = array_column((array) ($input['scene_plan']['scenes'] ?? []), null, 'id');
        $order = array_map('strval', array_keys($scenes));
        $planned = [];

        foreach ($rows as $shot) {
            $sceneOfShot = (string) strstr(is_string($shot['id'] ?? null) ? $shot['id'] : '', '_SH', true);

            if ($planned === [] || $planned[count($planned) - 1] !== $sceneOfShot) {
                $planned[] = $sceneOfShot;
            }
        }

        $absent = array_values(array_diff($order, $planned));
        $unknown = array_values(array_diff($planned, $order));
        $sceneFault = match (true) {
            $absent !== [] => 'kế hoạch thiếu shot của scene '.implode(', ', $absent).' — chưa đủ scene để kết luận shot nào mở scene sau scene nào',
            $unknown !== [] => 'kế hoạch có shot của scene không có trong nguồn ('.implode(', ', $unknown).')',
            $planned !== $order => 'thứ tự scene của kế hoạch ('.implode(' → ', $planned).') khác thứ tự của nguồn ('.implode(' → ', $order).')',
            default => null,
        };
        $result = ['errors' => $read['errors'], 'missing_evidence' => $missing, 'changes' => [], 'unresolved' => [], 'candidate' => null, 'candidate_errors' => []];
        $codes = array_map(static fn (array $error): string => (string) $error['code'], $read['errors']);
        $candidate = $document;

        $cutFaults = array_flip(array_map(static fn (array $error): string => (string) $error['path'], array_filter($read['errors'], static fn (array $error): bool => $error['code'] === 'MotoShotsScheduleCheck.cut.1')));

        if ($listed && $cutFaults !== [] && array_filter($codes, static fn (string $code): bool => ! str_starts_with($code, 'MotoShotsScheduleCheck.') || in_array($code, ['MotoShotsScheduleCheck.shots.1', 'MotoShotsScheduleCheck.shots.2'], true)) === []) {
            $opened = [];
            $previous = null;

            foreach ($rows as $i => $shot) {
                $id = is_string($shot['id'] ?? null) ? $shot['id'] : '';
                $sceneId = (string) strstr($id, '_SH', true);
                $first = ! isset($opened[$sceneId]);
                $opened[$sceneId] = true;
                $cut = $shot['cut'] ?? null;
                $path = "data.shots.{$i}.cut.0";

                if (! $first || ! isset($cutFaults[$path])) {
                    $previous = $id;

                    continue;
                }

                $transition = (array) ($scenes[$sceneId]['transition'] ?? []);
                $kind = (string) ($transition['kind'] ?? '');
                $reason = match (true) {
                    $sceneFault !== null => $sceneFault,
                    $previous === null => 'shot mở phim: nguồn không có transition cùng loại để đối chiếu',
                    $kind === '' || trim((string) ($transition['description'] ?? '')) === '' => "nguồn thiếu transition của {$sceneId}",
                    ! is_array($cut) || count($cut) !== 1 || ! is_array($cut[0]) || count($cut[0]) !== 2 => 'cut không phải đúng một hàng hai chuỗi',
                    $cut[0][0] !== $kind => "loại \"{$cut[0][0]}\" khác loại \"{$kind}\" của nguồn",
                    default => null,
                };

                if ($reason === null) {
                    $candidate['data']['shots'][$i]['cut'] = [['', '']];
                    $result['changes'][] = ['kind' => 'cut', 'shot' => $id, 'path' => $path, 'from' => $cut, 'to' => [['', '']], 'basis' => "{$id} mở {$sceneId} sau {$previous} của scene liền trước ".(string) strstr((string) $previous, '_SH', true)."; nguồn giữ transition {$kind}: ".(string) $transition['description']];
                } else {
                    $result['unresolved'][] = ['shot' => $id, 'path' => $path, 'actual' => (string) json_encode($cut, JSON_UNESCAPED_UNICODE), 'reason' => $reason];
                }

                $previous = $id;
            }
        }

        $converted = $result['changes'] === [] ? $read : self::canonicalOf($candidate, $context);
        $normalised = count($result['changes']);

        if ($converted['canonical'] !== null) {
            $shots = array_column((array) $converted['canonical']['data']['shots'], null, 'id');

            foreach ($missing as $entry) {
                [, , $i, , $j] = explode('.', $entry['path']);
                $played = array_column((array) ($shots[$entry['shot']]['action_spans'] ?? []), 0);
                $actionId = preg_match('/\AIN:actions\.([^.\s]+)\z/', $entry['ref'], $match) === 1 ? $match[1] : null;
                $target = $actionId === null ? null : MotoShotFilmInput::INPUT_EVIDENCE.'scene_plan.actions.'.$actionId;
                $reason = match (true) {
                    $actionId === null => 'không khớp đúng mẫu IN:actions.<id>',
                    MotoShotFilmInput::evidence($input, $target) === null => "đầu vào không có đúng một action {$actionId} trong scene_plan.actions",
                    ! in_array($actionId, $played, true) => "action {$actionId} không thuộc scene của shot hoặc không giao shot theo lịch",
                    in_array($target, (array) $candidate['data']['shots'][(int) $i]['evidence_refs'], true) => "shot đã dẫn {$target}",
                    default => null,
                };

                if ($reason === null) {
                    $candidate['data']['shots'][(int) $i]['evidence_refs'][(int) $j] = $target;
                    $result['changes'][] = ['kind' => 'evidence', 'shot' => $entry['shot'], 'path' => $entry['path'], 'from' => $entry['ref'], 'to' => $target, 'basis' => "đầu vào giữ action {$actionId} ở scene_plan.actions và shot {$entry['shot']} diễn action đó theo lịch"];
                } else {
                    $result['unresolved'][] = ['shot' => $entry['shot'], 'path' => $entry['path'], 'actual' => $entry['ref'], 'reason' => $reason];
                }
            }
        }

        if ($result['changes'] !== []) {
            $result['candidate'] = $candidate;
            $result['candidate_errors'] = count($result['changes']) === $normalised ? $converted['errors'] : self::canonicalOf($candidate, $context)['errors'];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $document  the answer as the provider sent it
     * @param  array<string, mixed>  $context  the check context the run pinned
     * @return ?array{metrics: array<string, mixed>, shots: list<array<string, mixed>>, notes: list<array<string, mixed>>, warnings: list<array<string, mixed>>} MotoShotsCameraCheck::choreography() of the converted plan, every shot and every note with its interval on the film; null when the run pinned no camera catalog or the answer does not convert. Read beside the stored check, never part of it
     */
    public static function cameraReport(array $document, array $context): ?array
    {
        if (! isset($context['camera_catalog'])) {
            return null;
        }

        $canonical = self::canonicalOf($document, $context)['canonical'];

        if ($canonical === null) {
            return null;
        }

        [$data, $errors] = MotoShotsFilmCheck::read((array) $canonical['data']);

        if ($errors !== []) {
            return null;
        }

        $catalog = (array) $context['camera_catalog'];
        $scenes = array_column((array) ($context['input']['scene_plan']['scenes'] ?? []), 'start_ms', 'id');
        $report = MotoShotsCameraCheck::choreography($data, (array) ($catalog['profile'] ?? []), array_values(array_map('strval', (array) ($context['input']['policy']['results']['hero_refs'] ?? []))), $catalog);
        $film = [];

        foreach ($report['shots'] as $index => $shot) {
            $start = (int) ($scenes[$shot['scene']] ?? 0) + $shot['start_ms'];
            $film[$shot['id']] = [$start, $start + $shot['length_ms']];
            $report['shots'][$index] = ['film_ms' => $film[$shot['id']]] + $shot;
        }

        foreach ($report['notes'] as $index => $note) {
            $report['notes'][$index]['film_ms'] = [$film[$note['shots'][0]][0], $film[$note['shots'][count($note['shots']) - 1]][1]];
        }

        return $report;
    }

    /** @var array<string, string> the step of the check each family of error codes belongs to */
    private const CHECK_STEPS = ['MotoShotsCompactCodec.' => 'decode', 'MotoShotsCameraCodec.' => 'decode', 'MotoShotsScheduleCheck.' => 'schedule', 'MotoShotsCameraCheck.' => 'camera', 'MotoShotsFilmCheck.' => 'semantic'];

    /**
     * @param  list<array<string, mixed>>  $errors  the errors of a moto-shots-v6 or moto-shots-v8 run
     * @param  array<string, mixed>  $context  the check context the run pinned
     * @return list<array<string, mixed>> the same errors, each with the step of the check that found it and the source it was held to — the schema of the answer, the scene plan of the input, the input, or the technique or range of the pinned camera catalog — where the check that found it named none
     */
    private static function located(array $errors, array $context): array
    {
        $catalog = MotoCameraCatalog::FORMAT.'@'.($context['camera_catalog']['version'] ?? '?');
        $input = (string) ($context['input_format'] ?? MotoContract::SHOTS_INPUT_V17);
        $sources = ['decode' => 'schema '.(string) ($context['format'] ?? MotoContract::SHOTS_FORMAT_V6), 'schedule' => $input.' scene_plan', 'camera' => $catalog, 'semantic' => $input];

        return array_values(array_map(static function (array $error) use ($sources): array {
            $step = 'semantic';

            foreach (self::CHECK_STEPS as $prefix => $name) {
                if (str_starts_with((string) $error['code'], $prefix)) {
                    $step = $name;
                }
            }

            return $error + ['step' => $step, 'source' => $sources[$step]];
        }, $errors));
    }

    /**
     * @param  ?array<string, mixed>  $response  the answer as the provider sent it
     * @param  array<string, mixed>  $context  the check context of a moto-shots-v5, moto-shots-v6 or moto-shots-v8 run
     * @param  list<array{code: string, path: string, message: string}>  $schema  what the schema of the run refuses in the answer
     * @return array<string, mixed> the check of MotoShotsFilmCheck on the converted plan, naming the format the model answered in, the codec and the schedule check; derivable false, with no converted plan, when the schema, the decoder or the schedule check refused the answer, unscored when the run pinned no camera catalog its codec reads by; canonical the format, the versions and the hash of the converted plan. Every error of a moto-shots-v6 or moto-shots-v8 run also names its step and its source (located())
     */
    private static function compactCheck(?array $response, array $context, array $schema): array
    {
        $cells = ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V8;
        $typed = $cells || ($context['format'] ?? null) === MotoContract::SHOTS_FORMAT_V6;
        $wire = match (true) {
            $cells => MotoContract::SHOTS_FORMAT_V8,
            $typed => MotoContract::SHOTS_FORMAT_V6,
            default => MotoContract::SHOTS_FORMAT_V5,
        };
        $codec = match (true) {
            $cells => MotoShotsCameraCodec::CELLS_VERSION,
            $typed => MotoShotsCameraCodec::VERSION,
            default => MotoShotsCompactCodec::VERSION,
        };
        $canonical = $typed ? MotoContract::SHOTS_CANONICAL_V1 : MotoContract::SHOTS_FORMAT_V4;
        $versions = ['format' => $wire, 'codec_version' => $codec, 'schedule_check_version' => MotoShotsScheduleCheck::VERSION];
        $status = is_string($response['status'] ?? null) ? $response['status'] : null;
        $refused = static fn (array $result): array => array_replace($result, $versions, ['derivable' => false, 'canonical' => null]);

        if ($response === null) {
            return $refused(MotoShotsFilmCheck::result(MotoShotsFilmCheck::UNSCORED, null, 'Phản hồi không đọc được JSON.'));
        }

        if (($response['format'] ?? null) !== $wire) {
            return $refused(MotoShotsFilmCheck::result(MotoShotsFilmCheck::UNSCORED, null, 'Phản hồi không theo định dạng '.$wire.'.'));
        }

        if ($schema !== []) {
            return $refused(MotoShotsFilmCheck::result(MotoShotsFilmCheck::FAIL, $status, null, array_map(static fn (array $violation): string => trim($violation['path'].' '.$violation['message']), $schema)));
        }

        if ($status === 'fail') {
            return $refused(MotoShotsFilmCheck::result(MotoShotsFilmCheck::FAIL, $status, 'Model trả status fail: '.implode('; ', (array) ($response['flags'] ?? []))));
        }

        try {
            $read = self::canonicalOf($response, $context);
        } catch (\InvalidArgumentException $e) {
            return $refused(MotoShotsFilmCheck::result(MotoShotsFilmCheck::UNSCORED, $status, $e->getMessage()));
        }

        if ($read['canonical'] === null) {
            return $refused(MotoShotsFilmCheck::result(MotoShotsFilmCheck::FAIL, $status, null, [], $typed ? self::located($read['errors'], $context) : $read['errors']));
        }

        $checked = MotoShotsFilmCheck::evaluate($read['canonical'], array_replace($context, ['format' => $canonical]), []);

        if ($typed) {
            $checked['errors'] = self::located((array) $checked['errors'], $context);
        }

        return array_replace($checked, $versions, [
            'derivable' => true,
            'canonical' => [
                'format' => $canonical,
                'codec_version' => $codec,
                'schedule_check_version' => MotoShotsScheduleCheck::VERSION,
                'hash' => \App\Video\Superyacht\Support\CanonicalJson::hash(['codec_version' => $codec, 'schedule_check_version' => MotoShotsScheduleCheck::VERSION, 'document' => $read['canonical']]),
            ],
        ]);
    }

    public function systemText(array $parts, array $schemas): string
    {
        $heading = (string) config('video.moto.shots.schema_heading');

        return implode("\n\n", [
            ...$parts,
            ...array_map(static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".MotoContract::compactSchema((string) $schema['content'])."\n```", $schemas),
        ]);
    }

    public function resources(string $projectId, array $plan): array
    {
        if (MotoShotFilmSource::isPlan($plan)) {
            $people = [];
            $descriptions = MotoShotFilmSource::characters($plan);
            $settings = MotoCharacterPlanner::settingsFor((array) $plan['shots']);

            foreach ($descriptions as $id => $description) {
                $people[$id] = app(\App\Services\Video\MotoCharacterReferenceService::class)->identityMaster($projectId, (string) $id, $description, $settings, false);
            }

            $continuity = [];
            $targets = array_values(array_unique(array_filter(array_map(static fn (array $shot): ?string => ($shot['transition_in']['kind'] ?? null) === 'continuous' ? ($shot['transition_in']['from_shot'] ?? null) : null, $plan['shots']))));

            if ($targets !== [] && (string) ($plan['resource_stage_id'] ?? '') !== '') {
                try {
                    $frames = app(\App\Services\Video\MotoKeyframeSourceService::class);
                    $context = $frames->context($projectId);

                    if ((string) $context['stage']->id === (string) $plan['resource_stage_id']) {
                        foreach ($targets as $target) {
                            $frame = $frames->approvedFrame($context, $target);

                            if ($frame !== null && $frames->keyframeProblem($context, $frame['image']) === null) {
                                $artifact = $frame['framed'] ? $frame['handoff'] : $frame['master'];

                                if ($artifact !== null) {
                                    $continuity[$target] = (string) $artifact->id;
                                }
                            }
                        }
                    }
                } catch (RuntimeException) {
                    // The missing keyframe remains a reference requirement; source gates report the exact cause.
                }
            }

            $resources = self::filmResources($plan, $this->chosenPlates($projectId), $this->viewImages($projectId), $this->references->bindings($projectId, $plan['shots'], []) ?? [], $people, $continuity);
            $ids = array_values(array_unique(array_filter(array_merge([], ...array_values(array_map(static fn (array $row): array => array_column(array_column($row['needs'], 'candidate'), 'artifact_id'), $resources))))));
            $artifacts = $ids === [] ? collect() : VideoArtifact::query()->where('project_id', $projectId)->whereIn('id', $ids)->get(['id', 'storage_disk', 'storage_path'])->keyBy('id');

            foreach ($resources as &$resource) {
                foreach ($resource['needs'] as &$need) {
                    $id = $need['candidate']['artifact_id'] ?? null;
                    $artifact = $id === null ? null : $artifacts->get($id);

                    if ($id !== null && ($artifact === null || ! \Illuminate\Support\Facades\Storage::disk((string) $artifact->storage_disk)->exists((string) $artifact->storage_path))) {
                        $need['candidate'] = null;
                        $need['problem'] = 'File tham chiếu không còn hoặc không thuộc dự án.';
                    }
                }

                unset($need);
                $missing = array_filter($resource['needs'], static fn (array $need): bool => $need['problem'] !== null);
                $resource['readiness'] = $missing === [] ? 'ready' : (array_filter($missing, static fn (array $need): bool => $need['kind'] === 'environment') !== [] ? 'waiting_background' : 'waiting_reference');
            }

            unset($resource);

            return $resources;
        }

        $views = $this->viewImages($projectId);
        $plates = $this->chosenPlates($projectId);
        $resources = [];
        $bindings = $this->references->bindings($projectId, array_values((array) ($plan['shots'] ?? [])), array_values((array) ($plan['finished_states'] ?? [])));

        foreach ((array) ($plan['shots'] ?? []) as $shot) {
            $resources[(string) $shot['id']] = self::readiness($shot, $views, $plates, (array) ($plan['finished_states'] ?? []), $bindings);
        }

        return $resources;
    }

    /**
     * @return array<string, string> the artifact of every chosen background image a shot may take, by background: the images the location step hands on (LocationSourceService::handedImages) whose artifact still belongs to the project — found with one query over all the chosen artifact ids, whatever the number of plates. A set whose plates render on their own hands every choice whose image is still the one that was chosen; in a set rendered under the shared reference a plate whose image no longer belongs to the image plan — a variant whose standard image changed or cannot be used — is not among them, so a shot that needs it waits for its background
     */
    public function chosenPlates(string $projectId): array
    {
        $handed = array_filter($this->locations->handedImages($projectId), static fn (mixed $chosen): bool => is_array($chosen) && is_string($chosen['artifact_id'] ?? null));
        $ids = array_values(array_unique(array_column($handed, 'artifact_id')));
        $found = $ids === [] ? [] : array_flip(VideoArtifact::query()->whereIn('id', $ids)->where('project_id', $projectId)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
        $plates = [];

        foreach ($handed as $background => $chosen) {
            if (isset($found[$chosen['artifact_id']])) {
                $plates[(string) $background] = (string) $chosen['artifact_id'];
            }
        }

        return $plates;
    }

    /**
     * @param  array<string, mixed>  $plan  the handoff of a moto-shots-v4 plan (MotoShotFilmPlanner::plan())
     * @param  array<string, string>  $plates  the artifact of every chosen background image
     * @return array<string, array{readiness: string, needs: list<array<string, mixed>>}> for every shot, the background images of its uses as they stand now; its readiness stays unknown, since no reference, 3D or render step reads this format yet
     */
    public static function filmResources(array $plan, array $plates, array $views = [], array $bindings = [], array $people = [], array $continuity = []): array
    {
        $resources = [];

        foreach ((array) ($plan['shots'] ?? []) as $shot) {
            $needs = [];

            foreach (MotoShotFilmSource::needs($shot) as $index => $need) {
                $id = $need['kind'] === 'design' ? MotoReferencePlanner::partNeedId($shot['id'], $need['target']) : $shot['id'].'#'.($index + 1);
                $candidate = null;
                $problem = null;

                if ($need['kind'] === 'environment') {
                    $candidate = isset($plates[$need['target']]) ? ['source' => $need['target'], 'artifact_id' => $plates[$need['target']]] : null;
                    $problem = $candidate === null ? $need['target'].' chưa có ảnh nền đã duyệt' : null;
                } elseif ($need['kind'] === 'identity') {
                    $first = array_key_first($views);
                    $candidate = $first === null ? null : ['source' => $first, 'artifact_id' => $views[$first]];
                    $problem = $candidate === null ? 'Chưa có model sheet đã duyệt' : null;
                } elseif ($need['kind'] === 'design') {
                    $candidate = $bindings[$id]['candidate'] ?? null;
                    $problem = $bindings[$id]['problem'] ?? ($candidate === null ? 'Chưa có ảnh hình học đã duyệt của '.$need['target'] : null);
                } else {
                    $candidate = isset($continuity[$need['target']]) ? ['source' => $need['target'], 'artifact_id' => $continuity[$need['target']]] : null;
                    $problem = $candidate === null ? 'Cần keyframe đã duyệt còn hợp lệ của '.$need['target'] : null;
                }

                $needs[] = $need + ['candidate' => $candidate, 'problem' => $problem];
            }

            foreach (MotoShotFilmSource::people($shot) as $person) {
                $held = $people[$person['character']] ?? ['source' => null, 'problem' => 'Chưa có master nhân vật đã duyệt'];
                $needs[] = ['kind' => 'character', 'target' => $person['character'], 'purpose' => 'Character identity from the pinned script', 'candidate' => $held['source'] === null ? null : ['source' => $person['character'], 'artifact_id' => $held['source']['master_artifact_id']], 'problem' => $held['problem']];
            }

            $missing = array_filter($needs, static fn (array $need): bool => $need['problem'] !== null);
            $resources[(string) $shot['id']] = [
                'readiness' => $missing === [] ? 'ready' : (array_filter($missing, static fn (array $need): bool => $need['kind'] === 'environment') !== [] ? 'waiting_background' : 'waiting_reference'),
                'needs' => $needs,
                'plan_valid' => ($plan['status'] ?? null) === 'ok' && ! ($plan['blocking'] ?? true),
                'execution_gaps' => array_values(array_filter($plan['execution_gaps'], static fn (array $gap): bool => in_array($gap['source_action_id'], array_column($shot['actions'], 'action_id'), true))),
                'render_readiness' => 'requires_selected_mode_and_provider_checks',
            ];
        }

        return $resources;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the derived plan
     * @param  array<string, string>  $views  the artifact of every approved model sheet view
     * @param  array<string, string>  $plates  the artifact of every chosen background image
     * @param  list<string>  $finished  the finished build states the model sheet shows
     * @param  ?array<string, array{candidate: ?array<string, mixed>, problem: ?string}>  $bindings  the image the Reference plan binds to each design and identity need by need id, null when no plan could be built
     * @return array{readiness: string, needs: list<array<string, mixed>>} each reference need with the image that answers it now, or why none does, and whether the shot waits for a background, a reference or nothing
     */
    public static function readiness(array $shot, array $views, array $plates, array $finished, ?array $bindings = null): array
    {
        $needs = [];
        $waitingBackground = ($shot['environment']['mode'] ?? null) === 'request';
        $waitingReference = false;
        $background = $shot['environment']['background'] ?? null;

        if (is_string($background) && ! isset($plates[$background])) {
            $waitingBackground = true;
        }

        $inFrame = array_values(array_unique(array_filter(array_column((array) ($shot['parts'] ?? []), 'part'), 'is_string')));
        $asked = array_values(array_filter((array) $shot['reference_needs'], static fn (array $need): bool => $need['kind'] === 'design'));
        $unasked = array_values(array_diff($inFrame, array_column($asked, 'target')));
        $derived = $bindings === null ? [] : array_map(static fn (string $part): array => ['kind' => 'design', 'target' => $part, 'purpose' => ''], $unasked);

        foreach ([...array_values((array) $shot['reference_needs']), ...$derived] as $index => $need) {
            $bound = $bindings[$need['kind'] === 'design' ? MotoReferencePlanner::partNeedId((string) $shot['id'], (string) $need['target']) : $shot['id'].'#'.($index + 1)] ?? null;

            if (in_array($need['kind'], ['design', 'identity'], true) && $bindings !== null) {
                $needs[] = $need + ['candidate' => $bound['candidate'] ?? null, 'problem' => $bound === null ? 'Reference chưa lập được cho nhu cầu này' : $bound['problem']];
                $waitingReference = $waitingReference || ($bound['candidate'] ?? null) === null;

                continue;
            }
            $candidate = null;
            $problem = null;

            if ($need['kind'] === 'environment') {
                $target = is_string($need['target']) ? $need['target'] : null;
                $candidate = $target !== null && isset($plates[$target]) ? ['source' => $target, 'artifact_id' => $plates[$target]] : null;
                $problem = $candidate === null ? ($target === null ? 'chờ nền bổ sung' : "{$target} chưa có ảnh nền đã duyệt") : null;
                $waitingBackground = $waitingBackground || $candidate === null;
            } elseif ($need['kind'] === 'continuity') {
                $candidate = ['source' => (string) $need['target'], 'artifact_id' => null];
                $problem = null;
            } elseif (! in_array($shot['state'], $finished, true)) {
                $problem = 'chưa có ảnh tham chiếu cho build state '.($shot['state'] ?? 'null').' — model sheet là xe hoàn thiện';
                $waitingReference = true;
            } else {
                $view = self::nearestView((array) $shot['camera'], array_keys($views));
                $candidate = $view === null ? null : ['source' => $view, 'artifact_id' => $views[$view]];
                $problem = $view === null ? 'model sheet chưa có ảnh đã duyệt cho góc này' : null;
                $waitingReference = $waitingReference || $view === null;
            }

            $needs[] = $need + ['candidate' => $candidate, 'problem' => $problem];
        }

        return [
            'readiness' => $waitingBackground ? 'waiting_background' : ($waitingReference ? 'waiting_reference' : 'ready'),
            'needs' => $needs,
        ];
    }

    /**
     * @param  array<string, mixed>  $camera
     * @param  list<string>  $available  the model sheet views with an approved image
     * @return ?string the model sheet view closest to the camera: the plan view from high above, otherwise the side or three-quarter view nearest in azimuth among the whole-motorcycle views; the three-quarter front view when the camera has no azimuth
     */
    public static function nearestView(array $camera, array $available): ?string
    {
        $cameras = (array) config('video.moto.model_sheet.cameras');
        $elevation = is_numeric($camera['elevation_deg'] ?? null) ? (float) $camera['elevation_deg'] : 0.0;

        if ($elevation >= self::PLAN_ELEVATION) {
            return in_array('MS6', $available, true) ? 'MS6' : null;
        }

        $azimuth = is_numeric($camera['azimuth_deg'] ?? null) ? (float) $camera['azimuth_deg'] : null;

        if ($azimuth === null) {
            return in_array('MS1', $available, true) ? 'MS1' : null;
        }

        $best = null;
        $gap = 361.0;

        foreach ($cameras as $id => $view) {
            if (! in_array($id, $available, true) || ! is_numeric($view['azimuth_deg'] ?? null)) {
                continue;
            }

            $difference = abs(fmod($azimuth - (float) $view['azimuth_deg'] + 540.0, 360.0) - 180.0);

            if ($difference < $gap) {
                [$best, $gap] = [(string) $id, $difference];
            }
        }

        return $best;
    }

    /** @return array<string, string> the artifact of every view of the approved model sheet, empty while no model sheet is approved */
    private function viewImages(string $projectId): array
    {
        try {
            $sheet = $this->sheets->approvedSheet($projectId, false);
        } catch (RuntimeException) {
            return [];
        }

        $review = VideoPlanningStage::query()->whereKey($sheet['review_stage_id'])->where('project_id', $projectId)
            ->where('stage', PlanningStageName::MODEL_SHEET_REVIEW->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->first();

        return collect((array) ($review?->output_json['crops'] ?? []))
            ->filter(static fn (mixed $crop): bool => is_array($crop) && is_string($crop['view_id'] ?? null) && is_string($crop['artifact_id'] ?? null))
            ->mapWithKeys(static fn (array $crop): array => [$crop['view_id'] => $crop['artifact_id']])
            ->all();
    }
}
