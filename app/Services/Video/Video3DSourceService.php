<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Video3DModel;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\Video3DEnvironmentRepositoryInterface;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Moto\MotoCharacterPlanner;
use App\Video\Moto\MotoDesign;
use App\Video\Moto\MotoLocationLayout;
use App\Video\Moto3D\Moto3DCoordinates;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\MotoEnvironmentBuilder;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/**
 * The approved sources of the 3D module, read only through the approved chains: the design behind the approved model
 * sheet, the approved model sheet, the approved Parts Detail images, the approved scene and shot plans, the approved
 * environment and the approved character references. Nothing is "the latest run": every source is pinned by id and hash
 * and the list hashes to a source fingerprint. Each missing source is named in Vietnamese, as a person fixes it.
 * Not final: a test gives the two AI tasks their sources through it without building the whole chain of approvals.
 */
class Video3DSourceService
{
    /** @var string the version of the source list a model fingerprint is computed over */
    public const MODEL_SOURCES = 'moto-3d-model-sources-v1';

    /** @var string the version of the source list a shot plan fingerprint is computed over (v2: the approved script pinned by stage id and content hash when the shot shows a person) */
    public const SHOT_SOURCES = 'moto-3d-shot-sources-v2';

    /** @var string the chains readChain() reads for the sources of a shot: the approved shot plan, the approved scene plan, the approved set, the approved character references, the 3D model in use, and the code of a design image (followed by its id) */
    public const CHAIN_SHOTS = 'shots';

    public const CHAIN_SCENES = 'scenes';

    public const CHAIN_SET = 'set';

    public const CHAIN_CHARACTERS = 'characters';

    public const CHAIN_MODEL = 'model';

    public const CHAIN_IMAGE_CODE = 'image_code:';

    /** @var string the chain of the approved design the 3D model in use is built from: its parts and connections (read only for an execution) */
    public const CHAIN_DESIGN = 'design';

    /** @var string the chain of the approved script: its token and the characters of its document (read only for a shot that shows a person) */
    public const CHAIN_SCRIPT = 'script';

    /** @var string the mark of a run of reads made for a page: every chain is read as it is stored (storedChain()); its value is whether the requirements of a film shot are left out (forDisplay()) */
    private const STORED = 'stored';

    /** @var string the chain of the floor plans the approved shot plan pins: every environment it names by id, read once and kept only while whole, and the group approved now (read only for a shot that pins one) */
    public const CHAIN_LAYOUT = 'layout';

    /** @var string the version of what forExecution() adds to the sources of a shot for the execution draft */
    public const EXECUTION_INPUTS = 'moto-3d-execution-inputs-v1';

    public function __construct(
        private readonly ModelSheetService $sheets,
        private readonly PartsDetailService $partsDetail,
        private readonly SceneSourceService $scenes,
        private readonly ShotSourceService $shots,
        private readonly LocationSourceService $locations,
        private readonly MotoCharacterReferenceService $characters,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly Video3DModelRepositoryInterface $models,
        private readonly ScriptSourceService $scripts,
        private readonly Video3DEnvironmentRepositoryInterface $environments,
    ) {}

    /**
     * @return array{ready: bool, missing: list<string>, gaps: list<string>, design: ?array{stage_id: string, canonical_hash: string, data: array<string, mixed>}, model_sheet: ?array{set_id: string, review_stage_id: string, image_id: string, artifact_id: string, sha256: string, code: string}, parts_detail: list<array{image_id: string, artifact_id: string, sha256: string, code: string, parts: list<string>}>, sources: list<array{kind: string, id: string, sha256: string}>, images: list<array{position: int, kind: string, artifact_id: string, sha256: string, image_code: string, parts: list<string>}>, source_fingerprint: ?string} the sources a 3D model is built from; ready when the design and its model sheet are approved and whole. Approved Parts Detail images are pinned with them when there are any; having none is a gap and does not hold the build
     */
    public function forModel(string $projectId): array
    {
        return ModelSheetService::readOnce(function () use ($projectId): array {
            $missing = [];
            $gaps = [];
            $design = null;
            $sheet = null;

            try {
                [$stage, $canonicalHash] = $this->sheets->approvedSource($projectId);
                $data = self::designData($stage);

                if (array_filter((array) ($data['parts'] ?? []), 'is_array') === []) {
                    $missing[] = 'Thiết kế đã duyệt không có part nào — không dựng được mô hình 3D.';
                } else {
                    $design = ['stage_id' => (string) $stage->id, 'canonical_hash' => (string) $canonicalHash, 'data' => $data];
                }
            } catch (RuntimeException $e) {
                $missing[] = 'Chưa có thiết kế đã duyệt: '.$e->getMessage();
            }

            foreach ((array) ($design['data']['parts'] ?? []) as $part) {
                if (is_array($part) && ($part['present'] ?? true) !== false && ! is_array($part['extent'] ?? null)) {
                    $missing[] = 'Part '.($part['id'] ?? '?').' chưa có vị trí (extent) trong thiết kế đã duyệt.';
                }
            }

            if ($design !== null) {
                try {
                    Moto3DCoordinates::xAnchorFromParts(array_values(array_filter((array) $design['data']['parts'], 'is_array')));
                } catch (\InvalidArgumentException) {
                    $missing[] = 'Không part nào có mặt trong cấu hình mặc định có extent — không đặt được gốc toạ độ.';
                }
            }

            try {
                $approved = $this->sheets->approvedSheet($projectId);
                $sheet = [
                    'set_id' => (string) $approved['set_id'],
                    'review_stage_id' => (string) $approved['review_stage_id'],
                    'image_id' => (string) $approved['master_image_id'],
                    'artifact_id' => (string) $approved['master_artifact_id'],
                    'sha256' => (string) $approved['master_artifact_sha256'],
                    'code' => (string) $this->images->findImageCode($approved['master_image_id']),
                ];

                if ($design !== null && $approved['design_stage_id'] !== $design['stage_id']) {
                    $missing[] = 'Model Sheet đã duyệt thuộc bản thiết kế khác bản đang dùng — duyệt lại model sheet.';
                }
            } catch (RuntimeException $e) {
                $missing[] = 'Chưa có Model Sheet đã duyệt: '.$e->getMessage();
            }

            [$details, $detailProblem] = $this->partsDetailMasters($projectId);

            // The geometry comes from the approved design alone: without approved Parts Detail the model is built all the same.
            if ($detailProblem !== null) {
                $gaps[] = $detailProblem.' Mô hình vẫn dựng được từ thiết kế đã duyệt.';
            }

            $sources = [];
            $images = [];

            if ($design !== null) {
                $sources[] = ['kind' => 'design', 'id' => $design['stage_id'], 'sha256' => $design['canonical_hash']];
            }

            if ($sheet !== null) {
                $sources[] = ['kind' => 'model_sheet', 'id' => $sheet['artifact_id'], 'sha256' => $sheet['sha256']];
                $images[] = ['position' => 1, 'kind' => 'model_sheet', 'artifact_id' => $sheet['artifact_id'], 'sha256' => $sheet['sha256'], 'image_code' => $sheet['code'], 'parts' => []];
            }

            foreach ($details as $detail) {
                $sources[] = ['kind' => 'parts_detail', 'id' => $detail['artifact_id'], 'sha256' => $detail['sha256']];
                $images[] = ['position' => count($images) + 1, 'kind' => 'parts_detail', 'artifact_id' => $detail['artifact_id'], 'sha256' => $detail['sha256'], 'image_code' => $detail['code'], 'parts' => $detail['parts']];
            }

            $ready = $missing === [];

            return [
                'ready' => $ready,
                'missing' => array_values(array_unique($missing)),
                'gaps' => $gaps,
                'design' => $design,
                'model_sheet' => $sheet,
                'parts_detail' => $details,
                'sources' => $sources,
                'images' => $images,
                'source_fingerprint' => $ready ? CanonicalJson::hash(['version' => self::MODEL_SOURCES, 'sources' => $sources]) : null,
            ];
        });
    }

    /**
     * @return array{ready: bool, missing: list<string>, gaps: list<string>, shot: ?array<string, mixed>, shot_token: ?array<string, mixed>, scene: ?array<string, mixed>, scene_token: ?array<string, mixed>, location: ?array<string, mixed>, location_id: ?string, environment_fingerprint: ?string, plate: ?array{background: string, image_id: string, artifact_id: string, sha256: string, code: string}, characters: list<array{id: string, artifact_id: string, sha256: string, code: string}>, script: ?array{stage_id: string, content_hash: string}, script_characters: ?list<array{id: string, role_ids: list<string>, description: ?string, pointer: string}>, model: ?array{id: string, sha256: string, status: string, lock_version: int, manifest: array<string, mixed>}, sources: ?array<string, mixed>, images: list<array{position: int, kind: string, artifact_id: string, sha256: string, image_code: string, parts: list<string>}>, source_fingerprint: ?string} the sources a 3D plan of one approved shot is built from; ready only when every one of them is approved and whole and the 3D model in use is approved and still current. script is the pin of the approved script (in the fingerprint) and script_characters the characters of its document that are people of the shot, each with the pointer of its description (Moto3DCharacterBody reads them); script null and script_characters [] for a shot without a person, both null when the script could not be read (a gap)
     */
    public function forShot(string $projectId, string $shotId): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotId): array {
            return ModelSheetService::sourceOnce(self::class.':shot', $projectId.':'.$shotId, function () use ($projectId, $shotId): array {
                $read = &ModelSheetService::readBag(self::class.':read:'.$projectId);

                return $this->shotSources($projectId, $shotId, $read);
            });
        });
    }

    /**
     * The sources of one shot as the screen shows them, derived by the code forShot() runs — the same value, with the same
     * source_fingerprint — from what the approved runs and choices stored (storedChain()): no run is evaluated again, no file is read
     * and the set of a film shot is not laid out (its shot carries no film_set). What a film shot asks of the 3D libraries
     * (Moto3DFilmShotSource::requirements()) is looked at only while no plan performs these very sources in full: such a plan met
     * it all. Every step that plans, approves, exports or sends reads forShot() or forExecution().
     *
     * @param  list<?string>  $performed  the source_fingerprint of every plan of the shot that performs it in full
     * @return array<string, mixed> forShot()
     */
    public function forDisplay(string $projectId, string $shotId, array $performed): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotId, $performed): array {
            $read = [self::STORED => ['value' => true]];
            $sources = $this->shotSources($projectId, $shotId, $read);

            if (! isset($sources['requirements']) || in_array($sources['source_fingerprint'], $performed, true)) {
                return $sources;
            }

            $read[self::STORED] = ['value' => false];

            return $this->shotSources($projectId, $shotId, $read);
        });
    }

    /**
     * The sources of several shots of one project in one read: the approved shot plan, the approved scene plan, the approved set, the approved character references and the 3D model in use are each read once (readChain()), and every shot is derived from them in memory by the code forShot() runs for one shot. The strict check of a whole timeline reads its shots here, where one forShot() per shot would read every chain again for every shot. Like forShot() it is one run of reads that writes nothing (ModelSheetService::readOnce()): the approved design and model sheet every chain holds itself to are read once in it.
     *
     * @param  list<string>  $shotIds  shots of the approved shot plan, SCnn_SHnn
     * @return array<string, array<string, mixed>> by shot id, what forShot() answers for that shot: the same value, with the same source_fingerprint
     */
    public function forShots(string $projectId, array $shotIds): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotIds): array {
            $read = &ModelSheetService::readBag(self::class.':read:'.$projectId);
            $found = [];

            foreach (array_values(array_unique($shotIds)) as $shotId) {
                $found[$shotId] = $this->shotSources($projectId, $shotId, $read);
            }

            return $found;
        });
    }

    /**
     * The sources of one shot as forShot() answers them — the same value with the same source_fingerprint — and what the execution draft of the shot is built from beside them, in the same run of reads (the approved shot plan is read once for both). Nothing it adds enters the fingerprint: the work, the people and the environment are of the approved shot plan and set the fingerprint already holds, the design is the one the 3D model in use is built from (its fingerprint holds the model, whose sources hold the design), and the neighbouring shots are of the same approved shot plan.
     *
     * @return array<string, mixed> forShot(), plus execution_inputs: ?array{version: string, shot_id: string, source_fingerprint: string, work_items: list<array<string, mixed>>, people: list<array<string, mixed>>, held_parts: array<string, mixed>, location: ?array<string, mixed>, environment: array{location: ?array<string, mixed>, shot: mixed, fingerprint: ?string, plate: ?array<string, mixed>}, design: array{stage_id: string, canonical_hash: string, parts: list<array<string, mixed>>, connections: list<array<string, mixed>>}, timeline: list<array<string, mixed>>} — the sources Moto3DExecutionDraft::build() reads, timeline the shots of the approved shot plan in their order (null while the sources are not ready or the design cannot be read), and execution_missing: list<string> why there are none
     */
    public function forExecution(string $projectId, string $shotId): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotId): array {
            $read = [];
            $sources = $this->shotSources($projectId, $shotId, $read);
            [$inputs, $missing] = $this->executionInputs($projectId, $sources, $read);

            return $sources + ['execution_inputs' => $inputs, 'execution_missing' => $missing];
        });
    }

    /**
     * forExecution() of several shots of one project in one run of reads, as forShots() reads forShot(): each approved chain, the design included, is read once.
     *
     * @param  list<string>  $shotIds  shots of the approved shot plan, SCnn_SHnn
     * @return array<string, array<string, mixed>> by shot id, what forExecution() answers for that shot
     */
    public function forExecutions(string $projectId, array $shotIds): array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotIds): array {
            $read = [];
            $found = [];

            foreach (array_values(array_unique($shotIds)) as $shotId) {
                $sources = $this->shotSources($projectId, $shotId, $read);
                [$inputs, $missing] = $this->executionInputs($projectId, $sources, $read);
                $found[$shotId] = $sources + ['execution_inputs' => $inputs, 'execution_missing' => $missing];
            }

            return $found;
        });
    }

    /**
     * @param  array<string, mixed>  $sources  shotSources() of the shot
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: ?array<string, mixed>, 1: list<string>} forExecution() execution_inputs, and why there are none
     */
    private function executionInputs(string $projectId, array $sources, array &$read): array
    {
        if (is_array($sources['shot']) && \App\Video\Moto\MotoShotFilmSource::isShot($sources['shot'])) {
            if (! $sources['ready']) {
                return [null, $sources['missing']];
            }

            $approved = $this->chain($projectId, self::CHAIN_SHOTS, $read);

            return [\App\Video\Moto3D\Moto3DFilmShotSource::inputs($sources['shot'], $approved['plan'], (string) $sources['source_fingerprint'], (array) ($sources['assets'] ?? []), (array) ($sources['requirements'] ?? []), array_intersect_key($sources, array_flip(['semantic_fingerprint', 'asset_fingerprint']))), []];
        }

        if (! $sources['ready'] || ! is_array($sources['shot']) || ! is_array($sources['model'])) {
            return [null, array_values((array) $sources['missing'])];
        }

        $shot = (array) $sources['shot'];

        try {
            $approved = $this->chain($projectId, self::CHAIN_SHOTS, $read);
            $design = (array) $this->chain($projectId, self::CHAIN_DESIGN, $read);
        } catch (RuntimeException $e) {
            return [null, ['Chưa đọc được thiết kế đã duyệt cho kế hoạch thực thi: '.$e->getMessage()]];
        }

        $built = collect((array) ($sources['model']['manifest']['sources'] ?? []))->first(static fn (mixed $source): bool => is_array($source) && ($source['kind'] ?? null) === 'design');

        if (! is_array($built) || ($built['id'] ?? null) !== ($design['stage_id'] ?? null) || ($built['sha256'] ?? null) !== ($design['canonical_hash'] ?? null)) {
            return [null, ['Thiết kế đã duyệt hiện hành không phải bản Mô hình Moto 3D đang dùng được dựng từ — tạo lại và duyệt mô hình ở màn Tham chiếu 3D.']];
        }

        return [[
            'version' => self::EXECUTION_INPUTS,
            'shot_id' => (string) $shot['id'],
            'source_fingerprint' => (string) $sources['source_fingerprint'],
            'work_items' => array_values(array_filter((array) ($shot['work_items'] ?? []), 'is_array')),
            'people' => array_values(array_filter((array) ($shot['people'] ?? []), 'is_array')),
            'held_parts' => (array) ($shot['held_parts'] ?? []),
            'location' => $sources['location'],
            'environment' => ['location' => $sources['location'], 'shot' => $shot['environment'] ?? null, 'fingerprint' => $sources['environment_fingerprint'], 'plate' => $sources['plate']],
            'design' => $design,
            'timeline' => array_values(array_filter((array) ($approved['plan']['shots'] ?? []), 'is_array')),
        ], []];
    }

    /**
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  what this run already read of the approved chains of the project, by chain: filled here, shared by every shot of the run
     * @return array<string, mixed> forShot()
     */
    private function shotSources(string $projectId, string $shotId, array &$read): array
    {
        $missing = [];
        $gaps = [];
        $shot = null;
        $shotToken = null;

        try {
            $approved = $this->chain($projectId, self::CHAIN_SHOTS, $read);
            $shotToken = (array) $approved['token'];
            $shot = collect((array) ($approved['plan']['shots'] ?? []))->firstWhere('id', $shotId);

            if (! is_array($shot)) {
                $missing[] = "Shot {$shotId} không có trong kế hoạch shot đã duyệt.";
                $shot = null;
            }
        } catch (RuntimeException $e) {
            $missing[] = 'Chưa có kế hoạch shot đã duyệt: '.$e->getMessage();
        }

        if (is_array($shot) && \App\Video\Moto\MotoShotFilmSource::isShot($shot)) {
            return $this->filmShotSources($projectId, $shot, $approved, $read);
        }

        [$scene, $sceneToken, $sceneProblem] = $this->scene($projectId, $shot, $read);

        if ($sceneProblem !== null) {
            $missing[] = $sceneProblem;
        }

        [$location, $environment, $plate, $locationProblems, $locationGaps] = $this->environment($projectId, $shot, $read);
        $missing = [...$missing, ...$locationProblems];
        $gaps = [...$gaps, ...$locationGaps];
        [$people, $peopleGaps] = $this->people($projectId, $shot, $read);
        $gaps = [...$gaps, ...$peopleGaps];
        [$script, $scriptCharacters, $scriptGaps] = $this->script($projectId, $shot, $read);
        $gaps = [...$gaps, ...$scriptGaps];
        [$model, $modelProblem] = $this->chain($projectId, self::CHAIN_MODEL, $read);

        if ($modelProblem !== null) {
            $missing[] = $modelProblem;
        }

        $locationId = is_array($location) ? (string) $location['id'] : null;
        $sources = $shotToken === null ? null : [
            'shot_token' => $shotToken,
            'scene_token' => $sceneToken,
            'environment_fingerprint' => $environment,
            'location_id' => $locationId,
            'characters' => array_map(static fn (array $row): array => ['id' => $row['id'], 'artifact_id' => $row['artifact_id'], 'sha256' => $row['sha256']], $people),
        ];
        $images = $plate === null ? [] : [['position' => 1, 'kind' => 'plate', 'artifact_id' => $plate['artifact_id'], 'sha256' => $plate['sha256'], 'image_code' => $plate['code'], 'parts' => []]];
        $ready = $missing === [];

        return [
            'ready' => $ready,
            'missing' => array_values(array_unique($missing)),
            'gaps' => $gaps,
            'shot' => $shot,
            'shot_token' => $shotToken,
            'scene' => $scene,
            'scene_token' => $sceneToken,
            'location' => $location,
            'location_id' => $locationId,
            'environment_fingerprint' => $environment,
            'plate' => $plate,
            'characters' => $people,
            'script' => $script,
            'script_characters' => $scriptCharacters,
            'model' => $model,
            'sources' => $sources,
            'images' => $images,
            'source_fingerprint' => $ready ? CanonicalJson::hash([
                'version' => self::SHOT_SOURCES,
                'shot_id' => $shotId,
                'sources' => $sources,
                'plate' => $plate === null ? null : ['artifact_id' => $plate['artifact_id'], 'sha256' => $plate['sha256']],
                'script' => $script,
                'model' => ['id' => $model['id'], 'sha256' => $model['sha256']],
            ]) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @return array<string, mixed> the sources of a film shot; its environment_fingerprint names the set the 3D stage builds (the location and its place, Moto3DFilmSet::forShot(); a shot that pins a floor plan stands in that floor plan instead), so two shots that look at one place through different backgrounds stand in the same set, while the semantic fingerprint keeps every field of the shot
     */
    private function filmShotSources(string $projectId, array $shot, array $approved, array &$read): array
    {
        $plan = $approved['plan'];
        $source = \App\Video\Moto3D\Moto3DFilmShotSource::class;
        ['shot' => $shot, 'faults' => $shapeFaults] = \App\Video\Moto3D\Moto3DFilmShotAdapter::normalized($shot);
        $requirements = ($read[self::STORED]['value'] ?? false) ? [] : $source::requirements($shot, $plan);

        foreach ($shapeFaults as $fault) {
            $requirements[] = $source::requirement('source_shape', $fault['path'], 'layout', 'missing', "{$fault['path']}: cần {$fault['expected']}, nguồn cho {$fault['actual']} — {$fault['resolution']}");
        }

        if ($shapeFaults !== []) {
            $shot[\App\Video\Moto3D\Moto3DFilmShotAdapter::SHAPE_FAULTS] = $shapeFaults;
        }
        [$model, $modelProblem] = $this->chain($projectId, self::CHAIN_MODEL, $read);
        $assets = [];
        $stale = false;

        if (is_array($model)) {
            $designSource = collect((array) ($model['manifest']['sources'] ?? []))->firstWhere('kind', 'design');
            $stale = ($designSource['id'] ?? null) !== ($plan['sources']['design']['design_stage_id'] ?? null);
        }

        $requirements[] = match (true) {
            ! is_array($model) => $source::requirement('model', 'vehicle', 'layout', 'missing', (string) ($modelProblem ?? 'Chưa có Mô hình Moto 3D đã duyệt.')),
            $stale => $source::requirement('model', 'vehicle', 'layout', 'stale', 'Mô hình 3D không dựng từ bản thiết kế mà kế hoạch shot đã ghim.'),
            default => $source::requirement('model', 'vehicle', 'layout', 'ready', 'Mô hình Moto 3D đã duyệt, dựng từ bản thiết kế kế hoạch shot ghim.'),
        };

        if (is_array($model) && ! $stale) {
            $assets[] = ['kind' => 'model', 'semantic_ref' => 'vehicle', 'model_id' => (string) $model['id'], 'sha256' => (string) $model['sha256'], 'pin' => ['lock_version' => $model['lock_version'] ?? null, 'design_stage_id' => $plan['sources']['design']['design_stage_id'] ?? null], 'role' => 'vehicle_geometry'];
            $nodes = array_column(array_filter((array) ($model['manifest']['parts'] ?? []), 'is_array'), null, 'part_id');

            foreach ((array) $shot['in_frame'] as $ref) {
                if (! str_starts_with((string) $ref, 'part:')) {
                    continue;
                }

                $node = $nodes[substr((string) $ref, 5)] ?? null;
                $requirements[] = $source::requirement('part_node', (string) $ref, 'layout', $node === null ? 'missing' : 'ready', $node === null ? "{$ref} không có node trong Mô hình Moto 3D đang dùng." : "{$ref} có node trong Mô hình Moto 3D đang dùng.");

                if ($node !== null) {
                    $assets[] = ['kind' => 'part_node', 'semantic_ref' => (string) $ref, 'model_id' => (string) $model['id'], 'sha256' => (string) $model['sha256'], 'node' => (string) $node['part_id'], 'pin' => ['lock_version' => $model['lock_version'] ?? null], 'role' => 'part_geometry'];
                }
            }
        }

        [$plates, $plateRequirements] = $this->filmPlates($projectId, $shot, $read);
        [$people, $peopleRequirements] = $this->filmPeople($projectId, $shot, $read);
        $assets = [...$assets, ...$plates, ...$people];
        [$layout, $layoutRequirements] = $this->filmLayout($projectId, $shot, $read);
        $requirements = [...self::builtObjects($requirements, $layout), ...$plateRequirements, ...$peopleRequirements, ...$layoutRequirements];
        $open = array_values(array_filter($requirements, static fn (array $row): bool => $row['state'] !== 'ready'));
        $missing = array_values(array_column(array_filter($open, static fn (array $row): bool => self::stopsFilm($row)), 'message'));
        $gaps = array_values(array_column(array_filter($open, static fn (array $row): bool => ! self::stopsFilm($row)), 'message'));
        $scene = collect($plan['content']['scene_plan']['scenes'])->firstWhere('id', $shot['scene']);
        $environment = CanonicalJson::hash(['location' => $shot['location'], 'place' => $shot['environment']['place'] ?? null]);
        $characters = array_values(array_map(static fn (array $asset): array => ['id' => substr($asset['semantic_ref'], 10), 'artifact_id' => $asset['artifact_id'], 'sha256' => $asset['sha256'], 'code' => $asset['image_code']], $people));
        $text = ['shot_token' => $approved['token'], 'scene_token' => $plan['sources']['scenes'] ?? null, 'environment_fingerprint' => $environment, 'location_id' => $shot['location']];
        $sources = $text + ['characters' => array_map(static fn (array $row): array => array_diff_key($row, ['code' => true]), $characters)];
        $prints = $source::fingerprints($shot, $text, $assets, is_array($model) ? $model : null);
        $opening = $shot['uses'][0]['background'] ?? null;
        $plate = collect($plates)->firstWhere('semantic_ref', $opening);
        $shot['inherited_state'] = $source::inheritedState($shot, $plan);
        $shot['results_policy'] = $source::resultsPolicy($plan);
        $location = $shot['environment']['place'];

        if ($layout !== null) {
            $shot['floor_plan'] = Moto3DEnvironmentCatalog::floorPlanObjects($layout);
        } elseif (is_array($model) && ! $stale && ! isset($read[self::STORED]) && \App\Video\Moto3D\Moto3DFilmSet::builds($shot)) {
            $filmSet = \App\Video\Moto3D\Moto3DFilmSet::forShot($shot, $model, (array) ($plan['shots'] ?? []));
            $location = $filmSet['location'];
            $shot['film_set'] = array_diff_key($filmSet, ['location' => true]);
        }

        return [
            'ready' => $missing === [], 'missing' => $missing, 'gaps' => $gaps, 'shot' => $shot, 'shot_token' => $approved['token'],
            'scene' => $scene, 'scene_token' => $plan['sources']['scenes'] ?? null, 'location' => $location, 'location_id' => $shot['location'],
            'environment_fingerprint' => $environment,
            'plate' => is_array($plate) ? ['background' => (string) $plate['semantic_ref'], 'image_id' => (string) $plate['image_id'], 'artifact_id' => (string) $plate['artifact_id'], 'sha256' => (string) $plate['sha256'], 'code' => (string) $plate['image_code']] : null,
            'characters' => $characters, 'script' => $plan['content']['beats'], 'script_characters' => $plan['content']['characters'],
            'model' => $model, 'sources' => $sources, 'layout' => $layout,
            'images' => array_values(array_map(static fn (array $asset, int $position): array => ['position' => $position + 1, 'kind' => 'plate', 'artifact_id' => (string) $asset['artifact_id'], 'sha256' => (string) $asset['sha256'], 'image_code' => (string) $asset['image_code'], 'parts' => []], $plates, array_keys($plates))),
            'assets' => $assets, 'requirements' => $requirements, 'capability' => $source::level($requirements),
            'semantic_fingerprint' => $prints['semantic_fingerprint'], 'asset_fingerprint' => $prints['asset_fingerprint'],
            'source_fingerprint' => $missing === [] ? CanonicalJson::hash($prints) : null,
        ];
    }

    /**
     * @param  list<array{code: string, ref: string, required_for: string, state: string, message: string}>  $requirements
     * @param  ?array<string, mixed>  $layout  the floor plan the shot pinned
     * @return list<array{code: string, ref: string, required_for: string, state: string, message: string}> the same requirements, the geometry of every object that stands in that floor plan ready
     */
    private static function builtObjects(array $requirements, ?array $layout): array
    {
        if ($layout === null) {
            return $requirements;
        }

        $environment = MotoEnvironmentBuilder::view($layout['manifest'], $layout['background'], $layout['pin']);

        return array_map(static fn (array $row): array => $row['code'] === 'geometry_profile' && Moto3DEnvironmentCatalog::builtObject($row['ref'], $environment) !== null
            ? ['state' => 'ready', 'message' => "{$row['ref']} có hình học trong mặt bằng rev {$layout['pin']['revision']} mà shot ghim."] + $row
            : $row, $requirements);
    }

    /** @param array{code: string, required_for: string} $row @return bool whether an open requirement keeps the 3D plan of a film shot from being made at all: its profile, its model, or the floor plan its place must be built from */
    private static function stopsFilm(array $row): bool
    {
        return in_array($row['code'], ['film_profile', 'model', 'source_shape'], true) || ($row['code'] === self::CHAIN_LAYOUT && $row['required_for'] === 'layout');
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: ?array<string, mixed>, 1: list<array{code: string, ref: string, required_for: string, state: string, message: string}>} the floor plan the shot pinned (MotoLocationLayout::ofShot()), and why it cannot be built in it; both empty for a shot planned before the floor plans, whose set comes from its place as it always did
     */
    private function filmLayout(string $projectId, array $shot, array &$read): array
    {
        $uses = $shot['environment']['uses'] ?? null;

        if (! is_array($uses)) {
            return [null, []];
        }

        $pinned = ($read[self::CHAIN_LAYOUT] ??= ['value' => $this->pinnedLayouts($projectId, $this->chain($projectId, self::CHAIN_SHOTS, $read)['plan'])])['value'];
        $found = MotoLocationLayout::ofShot((string) $shot['id'], $uses, $pinned['environments'], $pinned['in_use']);
        $source = \App\Video\Moto3D\Moto3DFilmShotSource::class;

        return [$found['layout'], array_map(static fn (array $problem): array => $source::requirement(self::CHAIN_LAYOUT, $problem['ref'], $problem['blocking'] ? 'layout' : 'full', $problem['state'], $problem['message']), $found['problems'])];
    }

    /**
     * @param  array<string, mixed>  $plan  the approved film handoff
     * @return array{environments: array<string, \App\Models\Video3DEnvironment>, in_use: ?array<string, mixed>} every environment a shot of the plan pins, read in one query and kept by id only while its stored hashes hold, and the group approved now
     */
    private function pinnedLayouts(string $projectId, array $plan): array
    {
        $ids = [];

        foreach ((array) $plan['shots'] as $shot) {
            foreach ((array) ($shot['environment']['uses'] ?? []) as $use) {
                $ids[] = $use['environment']['environment_id'] ?? null;
            }
        }

        try {
            $inUse = $this->locations->approvedText($projectId)['selection']['text'][MotoLocationLayout::KEY] ?? null;
        } catch (RuntimeException) {
            // With no set in use every pin is out of date, and each shot says so by its own uses.
            $inUse = null;
        }

        return [
            'environments' => $this->environments->findByIds($projectId, array_values(array_unique(array_filter($ids))))->filter->intact()->keyBy('id')->all(),
            'in_use' => $inUse,
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: list<array<string, mixed>>, 1: list<array{code: string, ref: string, required_for: string, state: string, message: string}>} for every background a use of the shot plays on, the chosen image of the approved set with its file hash and the uses it serves, read through the check of the approved set; a background with no valid image is a missing requirement of the full execution, never an empty list that reads as complete
     */
    private function filmPlates(string $projectId, array $shot, array &$read): array
    {
        $uses = [];

        foreach ((array) $shot['uses'] as $use) {
            if (is_string($use['background'] ?? null) && $use['background'] !== '') {
                $uses[$use['background']][] = (string) $use['use_id'];
            }
        }

        if ($uses === []) {
            return [[], []];
        }

        $source = \App\Video\Moto3D\Moto3DFilmShotSource::class;

        try {
            $set = $this->chain($projectId, self::CHAIN_SET, $read);
        } catch (RuntimeException $e) {
            return [[], array_map(static fn (string $background): array => $source::requirement('background_plate', $background, 'full', 'missing', "Ảnh nền {$background} chưa dùng được: bộ bối cảnh chưa duyệt đủ — ".$e->getMessage()), array_map('strval', array_keys($uses)))];
        }

        $assets = [];
        $requirements = [];

        foreach ($uses as $background => $useIds) {
            $row = collect((array) $set['manifest'])->firstWhere('background', $background);

            if (! is_array($row) || ! is_string($row['artifact_id'] ?? null) || ! is_string($row['sha256'] ?? null)) {
                $requirements[] = $source::requirement('background_plate', (string) $background, 'full', 'missing', "Ảnh nền {$background} chưa có ảnh đã chọn hợp lệ — bố cục chỉ theo số liệu địa điểm.");

                continue;
            }

            $assets[] = [
                'kind' => 'background', 'semantic_ref' => (string) $background, 'use_ids' => $useIds, 'image_id' => (string) ($row['image_id'] ?? ''), 'artifact_id' => (string) $row['artifact_id'], 'sha256' => (string) $row['sha256'],
                'image_code' => (string) $this->chain($projectId, self::CHAIN_IMAGE_CODE.($row['image_id'] ?? ''), $read), 'pin' => ['set_fingerprint' => $set['token']['source_fingerprint'] ?? null], 'role' => 'environment_plate',
            ];
            $requirements[] = $source::requirement('background_plate', (string) $background, 'full', 'ready', "Ảnh nền {$background} đã chọn và còn đúng hash.");
        }

        return [$assets, $requirements];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: list<array<string, mixed>>, 1: list<array{code: string, ref: string, required_for: string, state: string, message: string}>} for every character the shot shows or an action of it names, the approved reference master with its hash and the cell it answers; a character with none is a missing requirement of the full execution
     */
    private function filmPeople(string $projectId, array $shot, array &$read): array
    {
        $refs = [];

        foreach ([...(array) $shot['in_frame'], ...array_merge([], ...array_map(static fn (array $action): array => array_values((array) ($action['actor_refs'] ?? [])), array_values((array) $shot['actions'])))] as $ref) {
            if (is_string($ref) && str_starts_with($ref, 'character:')) {
                $refs[$ref] = substr($ref, 10);
            }
        }

        if ($refs === []) {
            return [[], []];
        }

        $source = \App\Video\Moto3D\Moto3DFilmShotSource::class;

        try {
            ['cells' => $cells, 'held' => $held] = $this->chain($projectId, self::CHAIN_CHARACTERS, $read);
        } catch (RuntimeException $e) {
            return [[], array_values(array_map(static fn (string $ref): array => $source::requirement('character_reference', $ref, 'full', 'missing', "Chưa đọc được ảnh tham chiếu đã duyệt của {$ref}: ".$e->getMessage()), array_keys($refs)))];
        }

        $assets = [];
        $requirements = [];

        foreach ($refs as $ref => $character) {
            $found = null;

            foreach ($held as $cellId => $entry) {
                if (($cells[$cellId]['character'] ?? null) === $character) {
                    $found = ['kind' => 'character', 'semantic_ref' => $ref, 'artifact_id' => (string) $entry['master_artifact_id'], 'sha256' => (string) $entry['master_sha256'], 'image_code' => (string) $entry['master_code'], 'pin' => ['cell_id' => (string) $cellId, 'decision_id' => $entry['decision_id'] ?? null], 'role' => 'character_reference'];

                    break;
                }
            }

            $requirements[] = $source::requirement('character_reference', $ref, 'full', $found === null ? 'missing' : 'ready', $found === null ? "{$ref} chưa có ảnh tham chiếu đã duyệt — người nộm 3D dựng theo số đo chung." : "{$ref} có ảnh tham chiếu đã duyệt.");

            if ($found !== null) {
                $assets[] = $found;
            }
        }

        return [$assets, $requirements];
    }

    /**
     * @param  bool  $checked  whether the approved sources the model was built from are read again and held to it; false for a page that only shows the model
     * @return array{0: ?array{id: string, sha256: string, status: string, lock_version: int, manifest: array<string, mixed>}, 1: ?string} the 3D model in use when it is approved and its sources still hold, else why there is none
     */
    public function modelInUse(string $projectId, bool $checked = true): array
    {
        if (($offline = Video3DTaskSupport::offline()) !== null) {
            return [null, $offline];
        }

        $record = $this->models->selectedOfProject($projectId);

        if ($record === null) {
            return [null, 'Chưa có Mô hình Moto 3D đã duyệt — tạo và duyệt ở khối "Mô hình Moto 3D" của màn Tham chiếu 3D trước.'];
        }

        $manifest = $record->manifest_json;

        if ($record->status !== Video3DModel::STATUS_APPROVED || ! is_array($manifest)) {
            return [null, 'Mô hình Moto 3D đang dùng (revision '.$record->revision.') cần cập nhật vì nguồn đã đổi — tạo lại và duyệt ở màn Tham chiếu 3D.'];
        }

        $current = $checked ? $this->forModel($projectId) : null;

        if ($current !== null && (! $current['ready'] || ! hash_equals((string) $current['source_fingerprint'], (string) $record->source_fingerprint))) {
            return [null, 'Nguồn của Mô hình Moto 3D đang dùng (revision '.$record->revision.') đã đổi — tạo lại và duyệt mô hình ở màn Tham chiếu 3D.'];
        }

        return [['id' => (string) $record->id, 'sha256' => (string) $record->model_sha256, 'status' => (string) $record->status, 'lock_version' => (int) $record->lock_version, 'manifest' => $manifest], null];
    }

    /**
     * @return array{0: list<array{image_id: string, artifact_id: string, sha256: string, code: string, parts: list<string>}>, 1: ?string} every approved Parts Detail image with the parts its approved crops answer now, or why there is none
     */
    private function partsDetailMasters(string $projectId): array
    {
        try {
            $preview = $this->partsDetail->preview($projectId);
            $state = $this->partsDetail->state($projectId, $preview);
        } catch (RuntimeException $e) {
            return [[], 'Chưa có Parts Detail đã duyệt: '.$e->getMessage()];
        }

        $references = array_column((array) $preview['plan']['references'], null, 'id');
        $parts = [];

        foreach ($references as $id => $reference) {
            $image = $state[$id]['crop']['master_image_id'] ?? null;

            if (($state[$id]['status'] ?? null) === 'approved' && is_string($image) && is_string($reference['part'] ?? null)) {
                $parts[$image][] = (string) $reference['part'];
            }
        }

        $masters = [];

        foreach ($this->images->findApprovedWithSelectedArtifact($projectId, PartsDetailService::MASTER) as $image) {
            $artifact = $image->artifact;

            if ($artifact === null || ! isset($parts[(string) $image->id])) {
                continue;
            }

            $masters[] = ['image_id' => (string) $image->id, 'artifact_id' => (string) $artifact->id, 'sha256' => (string) $artifact->sha256, 'code' => (string) $image->image_code, 'parts' => array_values(array_unique($parts[(string) $image->id]))];
        }

        usort($masters, static fn (array $a, array $b): int => strcmp($a['image_id'], $b['image_id']));

        return $masters === []
            ? [[], 'Chưa có ảnh Parts Detail nào đã duyệt.']
            : [$masters, null];
    }

    /**
     * @param  ?array<string, mixed>  $shot
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>, 2: ?string} the scene of the shot in the approved scene plan, the token of that plan, or why there is none
     */
    private function scene(string $projectId, ?array $shot, array &$read): array
    {
        try {
            $approved = $this->chain($projectId, self::CHAIN_SCENES, $read);
        } catch (RuntimeException $e) {
            return [null, null, 'Chưa có bản chia scene đã duyệt: '.$e->getMessage()];
        }

        if ($shot === null) {
            return [null, (array) $approved['token'], null];
        }

        $sceneId = (string) ($shot['scene'] ?? '');
        $scene = collect((array) ($approved['plan']['scenes'] ?? []))->firstWhere('id', $sceneId);

        return is_array($scene)
            ? [$scene, (array) $approved['token'], null]
            : [null, (array) $approved['token'], 'Scene '.($sceneId === '' ? '—' : $sceneId).' của shot '.$shot['id'].' không có trong bản chia scene đã duyệt.'];
    }

    /**
     * @param  ?array<string, mixed>  $shot
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: ?array<string, mixed>, 1: ?string, 2: ?array{background: string, image_id: string, artifact_id: string, sha256: string, code: string}, 3: list<string>, 4: list<string>} the approved location of the shot, the fingerprint of the approved set, the approved plate of the shot, what blocks and what is only missing detail
     */
    private function environment(string $projectId, ?array $shot, array &$read): array
    {
        if ($shot === null) {
            return [null, null, null, [], []];
        }

        $places = array_values(array_filter((array) ($shot['places'] ?? []), 'is_string'));

        try {
            $set = $this->chain($projectId, self::CHAIN_SET, $read);
        } catch (RuntimeException $e) {
            return [null, null, null, ['Bộ bối cảnh (Environment) chưa duyệt đủ: '.$e->getMessage()], []];
        }

        $fingerprint = (string) ($set['token']['source_fingerprint'] ?? '');
        $location = null;
        $problems = [];
        $gaps = [];

        if ($places === []) {
            $gaps[] = "Shot {$shot['id']} không gắn địa điểm nào — bối cảnh 3D chỉ có sàn giả định.";
        } else {
            $location = collect((array) $set['locations'])->firstWhere('id', $places[0]);

            if (! is_array($location)) {
                $problems[] = "Không có môi trường cho địa điểm {$places[0]} trong bộ bối cảnh đã duyệt.";
                $location = null;
            }
        }

        $background = $shot['environment']['background'] ?? null;
        $plate = null;

        if (is_string($background)) {
            $row = collect((array) $set['manifest'])->firstWhere('background', $background);

            if (is_array($row) && is_string($row['artifact_id'] ?? null) && is_string($row['sha256'] ?? null)) {
                $plate = ['background' => $background, 'image_id' => (string) ($row['image_id'] ?? ''), 'artifact_id' => (string) $row['artifact_id'], 'sha256' => (string) $row['sha256'], 'code' => (string) $this->chain($projectId, self::CHAIN_IMAGE_CODE.($row['image_id'] ?? ''), $read)];
            } else {
                $gaps[] = "Ảnh nền {$background} của shot {$shot['id']} chưa có ảnh đã duyệt — bố cục chỉ theo số liệu địa điểm.";
            }
        }

        return [$location, $fingerprint === '' ? null : $fingerprint, $plate, $problems, $gaps];
    }

    /**
     * @param  ?array<string, mixed>  $shot
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: list<array{id: string, artifact_id: string, sha256: string, code: string}>, 1: list<string>} the approved character reference master of every person of the shot, and the people that have none
     */
    private function people(string $projectId, ?array $shot, array &$read): array
    {
        if ($shot === null) {
            return [[], []];
        }

        $ids = self::personIds($shot);

        if ($ids === []) {
            return [[], []];
        }

        try {
            ['cells' => $cells, 'held' => $held] = $this->chain($projectId, self::CHAIN_CHARACTERS, $read);
        } catch (RuntimeException $e) {
            return [[], ['Chưa đọc được ảnh tham chiếu nhân vật đã duyệt: '.$e->getMessage()]];
        }

        $masters = [];

        foreach ($held as $cellId => $entry) {
            $character = $cells[$cellId]['character'] ?? null;

            if (is_string($character) && isset($ids[$character]) && ! isset($masters[$character])) {
                $masters[$character] = ['id' => $character, 'artifact_id' => (string) $entry['master_artifact_id'], 'sha256' => (string) $entry['master_sha256'], 'code' => (string) $entry['master_code']];
            }
        }

        $gaps = [];

        foreach (array_keys($ids) as $character) {
            if (! isset($masters[$character])) {
                $gaps[] = "Nhân vật {$character} chưa có ảnh tham chiếu đã duyệt — người nộm 3D dựng theo số đo chung.";
            }
        }

        ksort($masters);

        return [array_values($masters), $gaps];
    }

    /**
     * @param  array<string, mixed>  $shot
     * @return array<string, true> every person the shot shows or an action step names, by id, in that order
     */
    private static function personIds(array $shot): array
    {
        $ids = [];

        foreach ((array) ($shot['people'] ?? []) as $person) {
            if (is_array($person) && is_string($person['character'] ?? null)) {
                $ids[$person['character']] = true;
            }
        }

        foreach ((array) ($shot['action_timeline'] ?? []) as $step) {
            foreach ((array) ($step['actor_ids'] ?? []) as $actor) {
                if (is_string($actor) && preg_match('/^CH[0-9]{2}$/', $actor) === 1) {
                    $ids[$actor] = true;
                }
            }
        }

        return $ids;
    }

    /**
     * @param  ?array<string, mixed>  $shot
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     * @return array{0: ?array{stage_id: string, content_hash: string}, 1: ?list<array{id: string, role_ids: list<string>, description: ?string, pointer: string}>, 2: list<string>} the pin of the approved script and its characters that are people of the shot (each with the pointer of its description), or nothing for a shot without a person; both null with the gap when the script cannot be read
     */
    private function script(string $projectId, ?array $shot, array &$read): array
    {
        $ids = $shot === null ? [] : self::personIds($shot);

        if ($ids === []) {
            return [null, [], []];
        }

        try {
            $script = $this->chain($projectId, self::CHAIN_SCRIPT, $read);
        } catch (RuntimeException $e) {
            return [null, null, ['Chưa đọc được kịch bản đã duyệt cho thân và chiều cao nhân vật: '.$e->getMessage().' — người 3D dựng theo thân và chiều cao mặc định.']];
        }

        $characters = [];

        foreach (array_values((array) ($script['characters'] ?? [])) as $index => $character) {
            if (is_array($character) && is_string($character['id'] ?? null) && isset($ids[$character['id']])) {
                $characters[] = ['id' => $character['id'], 'role_ids' => array_values(array_filter((array) ($character['role_ids'] ?? []), 'is_string')), 'description' => is_string($character['description'] ?? null) ? $character['description'] : null, 'pointer' => '/data/characters/'.$index.'/description'];
            }
        }

        return [['stage_id' => (string) $script['token']['stage_id'], 'content_hash' => (string) $script['token']['content_hash']], $characters, []];
    }

    /**
     * @param  string  $name  a chain of readChain()
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  what this run already read, by chain: a chain is read the first time a shot asks for it and never again in the run
     * @return mixed what the chain answers
     *
     * @throws RuntimeException the one the chain threw when it was read, again for every shot that asks for it
     */
    private function chain(string $projectId, string $name, array &$read): mixed
    {
        if (! isset($read[$name])) {
            try {
                $read[$name] = ['value' => isset($read[self::STORED]) ? $this->storedChain($projectId, $name, $read) : $this->readChain($projectId, $name)];
            } catch (RuntimeException $e) {
                $read[$name] = ['error' => $e];
            }
        }

        if (isset($read[$name]['error'])) {
            throw $read[$name]['error'];
        }

        return $read[$name]['value'];
    }

    /**
     * readChain() of a chain the sources of a shot need, from what the approved run and choices stored (forDisplay()).
     *
     * @param  array<string, array{value?: mixed, error?: RuntimeException}>  $read  shotSources()
     *
     * @throws RuntimeException when the chain has nothing in use
     */
    private function storedChain(string $projectId, string $name, array &$read): mixed
    {
        if ($name === self::CHAIN_SHOTS) {
            return $this->shots->storedSource($projectId);
        }

        if ($name === self::CHAIN_SET) {
            return $this->locations->storedSource($projectId);
        }

        if ($name === self::CHAIN_MODEL) {
            return $this->modelInUse($projectId, false);
        }

        $approved = $this->chain($projectId, self::CHAIN_SHOTS, $read);
        $shots = array_values((array) ($approved['plan']['shots'] ?? []));

        if ($name === self::CHAIN_CHARACTERS) {
            $plan = MotoCharacterPlanner::planFor($shots, (array) ($approved['context']['characters'] ?? []), MotoCharacterPlanner::settingsFor($shots), $approved['metadata']);

            return ['cells' => array_column((array) $plan['cells'], null, 'id'), 'held' => $this->characters->approvedMasterCells($projectId, $plan)];
        }

        return match ($name) {
            self::CHAIN_SCENES => ['token' => (array) ($approved['source']['scenes'] ?? []), 'plan' => ['scenes' => array_map(static fn (array $shot): array => ['id' => $shot['scene'] ?? null], $shots)]],
            self::CHAIN_SCRIPT => ['token' => (array) ($approved['metadata'][ScriptSourceService::SELECTION_KEY] ?? throw new RuntimeException('Dự án chưa có kịch bản đã duyệt.')), 'characters' => []],
            default => $this->readChain($projectId, $name),
        };
    }

    /**
     * One read of an approved chain of the project, as the sources of a shot are derived from it. Protected so a test counts the reads and gives the chains of a fixture; nothing else overrides it.
     *
     * @param  string  $name  CHAIN_SHOTS (the approved shot plan), CHAIN_SCENES (the approved scene plan), CHAIN_SET (the approved set), CHAIN_CHARACTERS (the cells of the character reference plan by id and the approved master of each), CHAIN_SCRIPT (the token of the approved script and the characters of its document), CHAIN_MODEL (modelInUse()), CHAIN_DESIGN (the approved design behind the approved model sheet: stage_id, canonical_hash, parts, connections), or CHAIN_IMAGE_CODE followed by the id of a design image (its code)
     * @return mixed what the chain answers
     *
     * @throws RuntimeException when the chain is not approved or whole
     */
    /**
     * @return array<string, mixed> the data of a stored design: a moto-design-v4 design decoded with the fixed values its own run pinned, any other design as its run stored it
     *
     * @throws RuntimeException when a moto-design-v4 design cannot be read
     */
    private static function designData(VideoPlanningStage $stage): array
    {
        $rows = MotoDesign::decodedRows((string) $stage->raw_response, is_array($stage->input_json) ? $stage->input_json : []);

        return (array) ($rows === null ? ($stage->output_json['design']['data'] ?? []) : $rows['data']);
    }

    protected function readChain(string $projectId, string $name): mixed
    {
        if (str_starts_with($name, self::CHAIN_IMAGE_CODE)) {
            $imageId = substr($name, strlen(self::CHAIN_IMAGE_CODE));

            return $this->images->findImageCode($imageId === '' ? null : $imageId);
        }

        if ($name === self::CHAIN_DESIGN) {
            [$stage, $canonicalHash] = $this->sheets->approvedSource($projectId);
            $data = self::designData($stage);

            return [
                'stage_id' => (string) $stage->id,
                'canonical_hash' => (string) $canonicalHash,
                'parts' => array_values(array_filter((array) ($data['parts'] ?? []), 'is_array')),
                'connections' => array_values(array_filter((array) ($data['connections'] ?? []), 'is_array')),
            ];
        }

        if ($name === self::CHAIN_CHARACTERS) {
            $source = $this->characters->source($projectId);

            return ['cells' => array_column((array) $source['plan']['cells'], null, 'id'), 'held' => $this->characters->approvedMasterCells($projectId, $source['plan'])];
        }

        if ($name === self::CHAIN_SCRIPT) {
            $source = $this->scripts->approvedSource($projectId);

            return ['token' => (array) $source['token'], 'characters' => array_values(array_filter((array) ($source['document']['data']['characters'] ?? []), 'is_array'))];
        }

        return match ($name) {
            self::CHAIN_SHOTS => $this->shots->approvedSource($projectId),
            self::CHAIN_SCENES => $this->scenes->approvedSource($projectId),
            self::CHAIN_SET => $this->locations->approvedSource($projectId),
            self::CHAIN_MODEL => $this->modelInUse($projectId),
        };
    }
}
