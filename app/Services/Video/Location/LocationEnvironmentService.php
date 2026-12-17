<?php

declare(strict_types=1);

namespace App\Services\Video\Location;

use App\Enums\PlanningStageName;
use App\Models\Admin;
use App\Models\Video3DEnvironment;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\Video3DEnvironmentRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\LocationSourceService;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoLocationLayout;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\MotoEnvironmentBuilder;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The built environments of a Phase 5 set with floor plans, one for each place:
 * - build(): the floor plan of the text built by code into a revision a person may look at — no model and no cost;
 * - panel(): where every place of a set stands, as the Locations screen and the Environment tab show it, read only;
 * - tab(): the set the Environment tab shows, with its panel, read only;
 * - document(): one environment as the 3D viewer loads it;
 * - inUse(): every background of the approved set as the 3D engine builds it, which a scene of the Studio may play in.
 * Approving a group of them is an act on the text: LocationSourceService::approveLayout().
 */
final class LocationEnvironmentService
{
    /** @var int seconds after which a revision still being built is taken for one whose process stopped */
    private const BUILD_LEASE_SECONDS = 300;

    public const APPROVED = 'approved';

    public const READY = 'ready';

    public const BUILDING = 'building';

    public const FAILED = 'failed';

    public const MISSING = 'missing';

    private const GONE = 'Không tìm thấy dự án hoặc bạn không còn quyền trên dự án này.';

    public function __construct(
        private readonly LocationSourceService $sources,
        private readonly Video3DEnvironmentRepositoryInterface $environments,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PlanningStageStore $stageStore,
    ) {}

    /**
     * The places are reserved and published each under the project lock; the geometry is built between the two, outside
     * any transaction. What changed meanwhile closes the run instead of publishing it.
     *
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string}  $shown  the set the page showed
     * @param  int  $expectedVersion  the version of the selection the page showed
     * @param  list<string>  $locations  the places to build
     * @param  string  $operationId  a new one for every click; the same one sent again never builds twice
     * @return array{0: bool, 1: string} whether every place asked for now has a usable build, reason built, reused when nothing was left to build, or what went wrong
     */
    public function build(string $projectId, array $shown, int $expectedVersion, array $locations, string $operationId, Admin $actor): array
    {
        if (! Str::isUuid($operationId)) {
            return [false, 'Mã thao tác dựng không hợp lệ — tải lại trang.'];
        }

        $operationId = Str::lower($operationId);
        $locations = array_values(array_unique($locations));
        sort($locations);
        $payload = CanonicalJson::hash(['act' => 'build_environments', 'project_id' => $projectId, 'expected_version' => $expectedVersion, 'locations' => $locations] + $shown);

        if (($replay = $this->replay($projectId, $operationId, $payload)) !== null) {
            return $replay;
        }

        try {
            $prepared = $this->sources->prepareLayout($projectId, $shown, $expectedVersion);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            return [false, $e->getMessage()];
        }

        if ($locations === [] || array_diff($locations, array_keys($prepared['sources'])) !== []) {
            return [false, 'Địa điểm cần dựng không thuộc bộ bối cảnh này — tải lại trang.'];
        }

        $wanted = array_intersect_key($prepared['sources'], array_flip($locations));
        [$reserved, $answer] = DB::transaction(fn (): array => $this->reserve($projectId, $prepared, $wanted, $operationId, $payload, $actor));

        if ($answer !== null) {
            return $answer;
        }

        $built = [];

        foreach ($reserved as $id => $environment) {
            $source = $wanted[$environment->location_key];

            try {
                $built[$id] = MotoEnvironmentBuilder::build($source['place'], $source['backgrounds'], $source['frame'], $source['content_hash'], $source['subject']);
            } catch (\Throwable $e) {
                report($e);
                $built[$id] = null;
            }
        }

        return DB::transaction(fn (): array => $this->publish($projectId, $prepared, $reserved, $built, $actor));
    }

    /**
     * @param  array<string, mixed>  $prepared  LocationSourceService::prepareLayout()
     * @param  array<string, array<string, mixed>>  $wanted  its sources of the places asked for
     * @return array{0: array<string, Video3DEnvironment>, 1: ?array{0: bool, 1: string}} the revisions this run holds, by id, and no answer yet; or no revision and the answer. A build of the same source by the same builder that is still whole is used again, not made again
     */
    private function reserve(string $projectId, array $prepared, array $wanted, string $operationId, string $payload, Admin $actor): array
    {
        $project = $this->projects->lockProjectOrNull($projectId);
        $stageId = (string) $prepared['text']['stage']->id;

        if ($project === null || Gate::forUser($actor)->denies('update', $project)) {
            return [[], [false, self::GONE]];
        }

        if (($replay = $this->replay($projectId, $operationId, $payload)) !== null) {
            return [[], $replay];
        }

        if (($moved = $this->sources->layoutMoved($project, $prepared)) !== null) {
            return [[], [false, $moved]];
        }

        $usable = $this->environments->usableBySource($projectId, $stageId, array_map(static fn (array $source): string => $source['source_sha256'], $wanted), (string) current($wanted)['builder_version'])
            ->filter(static fn (Video3DEnvironment $environment): bool => $environment->intact(MotoLocationLayout::backgroundsOf($wanted[$environment->location_key])));
        $missing = array_values(array_diff(array_keys($wanted), $usable->keys()->all()));

        if ($missing === []) {
            return [[], [true, 'reused']];
        }

        foreach ($this->environments->buildingOfStage($projectId, $stageId, $missing) as $running) {
            if (self::live($running)) {
                return [[], [false, "{$running->location_key} đang được dựng ở một lượt khác — chờ lượt đó xong rồi tải lại trang."]];
            }

            $this->environments->saveLocked($running, ['status' => Video3DEnvironment::STATUS_FAILED, 'issues_json' => [self::issue('run_expired', $running->location_key, 'lượt dựng dừng giữa chừng — đã đóng để dựng lại.')]]);
        }

        $numbers = $this->environments->nextRevisions($projectId, $stageId, $missing);
        $token = (string) Str::uuid();
        $reserved = [];

        foreach ($missing as $location) {
            $environment = $this->environments->createBuilding([
                'project_id' => $projectId,
                'locations_stage_id' => $stageId,
                'location_key' => $location,
                'revision' => $numbers[$location],
                'source_sha256' => $wanted[$location]['source_sha256'],
                'catalog_sha256' => Moto3DEnvironmentCatalog::layoutRelease()['sha256'],
                'builder_version' => $wanted[$location]['builder_version'],
                'operation_id' => $operationId,
                'operation_payload_hash' => $payload,
                'run_token' => $token,
                'created_by' => (string) $actor->id,
            ]);
            $reserved[(string) $environment->id] = $environment;
        }

        return [$reserved, null];
    }

    /**
     * @param  array<string, mixed>  $prepared
     * @param  array<string, Video3DEnvironment>  $reserved  reserve()
     * @param  array<string, ?array<string, mixed>>  $built  MotoEnvironmentBuilder::build() of each, null when it stopped
     * @return array{0: bool, 1: string}
     */
    private function publish(string $projectId, array $prepared, array $reserved, array $built, Admin $actor): array
    {
        $project = $this->projects->lockProjectOrNull($projectId);

        if ($project === null) {
            return [false, self::GONE];
        }

        $moved = Gate::forUser($actor)->denies('update', $project) ? self::GONE : $this->sources->layoutMoved($project, $prepared);
        $problems = $moved === null ? [] : [$moved];

        foreach ($this->environments->lockByIds($projectId, array_keys($reserved)) as $id => $environment) {
            $location = (string) $environment->location_key;

            // A run another one has closed, or taken over, publishes nothing.
            if ($environment->status !== Video3DEnvironment::STATUS_BUILDING || $environment->run_token !== $reserved[$id]->run_token) {
                $problems[] = "Lượt dựng {$location} đã bị đóng — dựng lại.";

                continue;
            }

            $result = $built[$id];
            $issues = match (true) {
                $moved !== null => [self::issue('source_moved', $location, $moved)],
                $result === null => [self::issue('build_failed', $location, 'bộ dựng dừng vì lỗi chương trình — xem log.')],
                default => $result['issues'],
            };

            if ($moved !== null || $result === null || $result['blocked']) {
                $this->environments->saveLocked($environment, ['status' => Video3DEnvironment::STATUS_FAILED, 'issues_json' => $issues, 'assumptions_json' => $result['assumptions'] ?? []]);
                $problems[] = $moved ?? "Chưa dựng được {$location}: ".implode(' ', array_column(array_filter($issues, static fn (array $issue): bool => $issue['blocking']), 'message'));

                continue;
            }

            $manifest = CanonicalJson::encode($result['manifest']);
            $this->environments->saveLocked($environment, [
                'status' => Video3DEnvironment::STATUS_READY,
                'manifest_json' => $manifest,
                'manifest_sha256' => CanonicalJson::hashString($manifest),
                'cameras_json' => CanonicalJson::encode($result['cameras']),
                'assumptions_json' => $result['assumptions'],
                'issues_json' => $issues,
            ]);
        }

        return $problems === [] ? [true, 'built'] : [false, implode(' ', array_unique($problems))];
    }

    /** @return ?array{0: bool, 1: string} the answer to a build operation that already made revisions, null for a new one */
    private function replay(string $projectId, string $operationId, string $payload): ?array
    {
        $made = $this->environments->findByOperation($projectId, $operationId);

        return match (true) {
            $made->isEmpty() => null,
            ! hash_equals((string) $made->first()->operation_payload_hash, $payload) => [false, 'Mã thao tác này đã dùng cho một lượt dựng khác — tải lại trang.'],
            $made->contains('status', Video3DEnvironment::STATUS_BUILDING) => [false, 'Lượt dựng này đang chạy — chờ xong rồi tải lại trang.'],
            $made->contains('status', Video3DEnvironment::STATUS_FAILED) => [false, 'Lượt dựng này chưa xong cho '.$made->where('status', Video3DEnvironment::STATUS_FAILED)->implode('location_key', ', ').' — tải lại trang để xem lỗi.'],
            default => [true, 'built'],
        };
    }

    /**
     * @param  array<string, mixed>  $evaluation  LocationSourceService::inspect() of the stage
     * @param  array<string, mixed>  $selection  LocationSourceService::selection()
     * @param  ?Collection<int, Video3DEnvironment>  $read  the environments of the set in use when the caller has already read them (LocationSourceService::textInUse())
     * @return ?array{places: list<array<string, mixed>>, members: array<string, array{id: string, manifest_sha256: string}>, hash: ?string, approved_hash: ?string, approved: bool, approvable: bool} where the environments of a set stand, with at most two queries however many places it has; null for a set without floor plans, which asks the table nothing. members and hash are the group the page may approve: the newest whole build of the source of now for every place, hash null while one is missing
     */
    public function panel(string $projectId, VideoPlanningStage $stage, array $evaluation, array $selection, ?Collection $read = null): ?array
    {
        if (! MotoLocationLayout::applies($evaluation)) {
            return null;
        }

        $sources = $this->sources->layoutSources($stage, $evaluation);
        $inUse = ($selection['text']['stage_id'] ?? null) === (string) $stage->id ? ($selection['text'][MotoLocationLayout::KEY] ?? null) : null;
        $revisions = $this->environments->summariesOfStage($projectId, (string) $stage->id)->groupBy('location_key');
        $newest = [];

        foreach ($sources as $location => $source) {
            $newest[$location] = $revisions->get($location, collect())->first(static fn (Video3DEnvironment $row): bool => $row->source_sha256 === $source['source_sha256']
                && $row->builder_version === $source['builder_version'] && in_array($row->status, Video3DEnvironment::USABLE, true))?->id;
        }

        $pinned = array_column((array) ($inUse['places'] ?? []), 'environment_id');
        $read ??= collect();
        $asked = array_values(array_diff(array_unique(array_filter([...array_values($newest), ...$pinned])), $read->pluck('id')->all()));
        $whole = $read->concat($this->environments->findByIds($projectId, $asked))->filter(static fn (Video3DEnvironment $row): bool => $row->intact())->keyBy('id');
        $group = [];

        foreach ($newest as $location => $id) {
            $row = $id === null ? null : $whole->get($id);

            // A build that does not hold every background of the source whole is offered to be built again, never to be approved.
            if ($row !== null && $row->intact(MotoLocationLayout::backgroundsOf($sources[$location]))) {
                $group[$location] = $row;
            }
        }

        $complete = count($group) === count($sources);
        $hash = $complete ? MotoLocationLayout::group($group)['hash'] : null;
        $approved = $hash !== null && $hash === ($inUse['hash'] ?? null);

        return [
            'places' => array_map(fn (string $location): array => self::place(
                $sources[$location],
                $revisions->get($location, collect()),
                $group[$location] ?? null,
                $whole->get((string) ($inUse['places'][$location]['environment_id'] ?? '')),
            ), array_keys($sources)),
            'members' => array_map(static fn (Video3DEnvironment $row): array => ['id' => (string) $row->id, 'manifest_sha256' => (string) $row->manifest_sha256], $group),
            'hash' => $hash,
            'approved_hash' => $inUse['hash'] ?? null,
            'approved' => $approved,
            'approvable' => $complete && ! $approved,
        ];
    }

    /**
     * @return array<string, array{pin: array<string, mixed>, label: string, view: array<string, mixed>, stand: ?array<string, mixed>, supports: list<string>}> every background of the set in use, by background: what names it (MotoLocationLayout::pinOf()), its set with its own light and changes, where the motorcycle stands in it and the things its template can build; one query for all the places
     *
     * @throws RuntimeException when the project has no approved floor plans, or they are no longer whole
     */
    public function inUse(string $projectId): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $text = $this->sources->selection($projectId)['text'] ?? null;
        $group = $text[MotoLocationLayout::KEY] ?? throw new RuntimeException('Dự án chưa có mặt bằng 3D nào được duyệt — dựng và duyệt ở tab Môi trường trước.');
        $stage = $this->sources->locationStage($projectId, (string) ($text['stage_id'] ?? '')) ?? throw new RuntimeException('Bộ bối cảnh đang dùng không còn hoặc không thuộc dự án.');
        [$evaluation, $problem] = $this->sources->inspect($projectId, $stage, $flow);
        $environments = $this->environments->findByIds($projectId, array_column($group['places'], 'environment_id'));
        $problem ??= MotoLocationLayout::problem($group, $environments);

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        $shown = array_column(array_column($evaluation['derived']['images'], 'view'), null, 'id');
        $views = [];

        foreach ($environments as $environment) {
            $manifest = $environment->manifest();
            $cameras = $environment->cameras();
            $supports = array_column(Moto3DEnvironmentCatalog::forEnvironment($manifest)['templates'], 'supports', 'template_id')[$manifest['template_id']];

            foreach (array_keys($manifest['backgrounds']) as $background) {
                $pin = MotoLocationLayout::pinOf($group, $background);
                $views[$background] = [
                    'pin' => $pin,
                    'label' => "{$environment->location_key} · {$background} {$shown[$background]['name']}",
                    'view' => MotoEnvironmentBuilder::view($manifest, $background, $pin),
                    'stand' => MotoEnvironmentBuilder::stand($manifest, $cameras[$background] ?? null, $shown[$background]['uses'][0]['zone'] ?? null, (string) $background),
                    'supports' => $supports,
                ];
            }
        }

        ksort($views);

        return $views;
    }

    /** @return array<string, array{action: string, visual_intent: string}> what the request of a run told of each beat of the script, by beat; empty when the request is no longer kept */
    private function beats(VideoPlanningStage $stage): array
    {
        try {
            $payload = json_decode((string) $this->stageStore->payloadOf($stage), true);
        } catch (RuntimeException) {
            return [];
        }

        $beats = array_filter((array) (is_array($payload) ? ($payload['beats'] ?? []) : []), static fn (mixed $beat): bool => is_array($beat) && is_string($beat['id'] ?? null));

        return array_map(
            static fn (array $beat): array => ['action' => (string) ($beat['action'] ?? ''), 'visual_intent' => (string) ($beat['visual_intent'] ?? '')],
            array_column($beats, null, 'id'),
        );
    }

    /**
     * @param  ?string  $stageId  a run picked by the page that sent the person here; a run the project does not have is not taken
     * @return array{set: ?array{stage_id: string, revision: int, in_use: bool, content_hash: ?string, prompts_hash: ?string, version: int, usable: bool}, layout: ?array<string, mixed>, problem: ?string} the set the Environment tab shows — the run picked, else the set in use, else the newest one — with its panel(). layout null with a set: one without floor plans, whose images are still read on the Locations screen. usable: whether its text may be put in use, so that it can be built and approved
     */
    public function tab(string $projectId, ?string $stageId): array
    {
        $none = ['set' => null, 'layout' => null, 'problem' => null];

        try {
            $flow = $this->sources->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return ['problem' => $e->getMessage()] + $none;
        }

        $selection = $this->sources->selection($projectId);
        $usedId = $selection['text']['stage_id'] ?? null;
        $stage = ($stageId === null ? null : $this->sources->locationStage($projectId, $stageId))
            ?? ($usedId === null ? null : $this->sources->locationStage($projectId, (string) $usedId))
            ?? $this->stages->findSucceededStageOfKind($projectId, $this->stages->findLatestSucceededStageIdsOfKinds($projectId, [PlanningStageName::LOCATIONS])[PlanningStageName::LOCATIONS->value] ?? null, PlanningStageName::LOCATIONS);

        if ($stage === null) {
            return $none;
        }

        [$evaluation, $problem] = $this->sources->inspect($projectId, $stage, $flow);
        $planned = $problem === null && MotoLocationLayout::applies($evaluation);

        return [
            'set' => [
                'stage_id' => (string) $stage->id,
                'revision' => (int) $stage->planning_revision,
                'in_use' => $usedId === (string) $stage->id,
                'content_hash' => $evaluation['content_hash'] ?? null,
                'prompts_hash' => $planned ? LocationSourceService::prompts($evaluation['derived'], (array) $flow['adapter']->settings()['reference'])['hash'] : null,
                'version' => $selection['version'],
                'usable' => $planned && MotoCheckRules::usable($evaluation['check']),
            ],
            'layout' => $planned ? ['beats' => $this->beats($stage)] + $this->panel($projectId, $stage, $evaluation, $selection) : null,
            'problem' => $problem,
        ];
    }

    /**
     * @param  array<string, mixed>  $source  one row of LocationSourceService::layoutSources()
     * @param  Collection<int, Video3DEnvironment>  $revisions  every revision of the place, newest first
     * @param  ?Video3DEnvironment  $current  the newest whole build of the source of now
     * @param  ?Video3DEnvironment  $inUse  the approved build the set in use pins
     * @return array<string, mixed>
     */
    private static function place(array $source, Collection $revisions, ?Video3DEnvironment $current, ?Video3DEnvironment $inUse): array
    {
        $last = $revisions->first();
        $building = $last?->status === Video3DEnvironment::STATUS_BUILDING;
        $shown = $current ?? ($last?->status === Video3DEnvironment::STATUS_FAILED ? $last : null);
        $cameras = $current?->cameras() ?? [];

        return [
            'location' => (string) $source['place']['id'],
            'name' => (string) $source['place']['name'],
            'names' => self::names($source['place']),
            'state' => match (true) {
                $current !== null && $current->id === $inUse?->id => self::APPROVED,
                $current !== null => self::READY,
                $building && self::live($last) => self::BUILDING,
                $building, $last?->status === Video3DEnvironment::STATUS_FAILED => self::FAILED,
                default => self::MISSING,
            },
            'environment_id' => $current === null ? null : (string) $current->id,
            'revision' => $current?->revision,
            'in_use' => $inUse === null ? null : ['id' => (string) $inUse->id, 'revision' => (int) $inUse->revision],
            'issues' => array_values((array) ($shown?->issues_json ?? [])),
            'assumptions' => array_values((array) ($current?->assumptions_json ?? $source['place']['assumptions'])),
            'backgrounds' => array_map(static fn (array $background): array => [
                'id' => (string) $background['id'],
                'name' => (string) $background['name'],
                'uses' => $background['uses'],
                'framing' => $background['framing'] ?? null,
                'composition' => (string) ($background['framing']['composition'] ?? $background['composition']),
                'words' => (string) $background['camera'],
                'action_space' => $background['framing']['action_space'] ?? $background['action_space'],
                'landmarks' => $background['framing']['required_landmarks'] ?? $background['landmarks'],
                'lighting' => (string) $background['lighting'],
                'visible' => [...$background['visible_architecture'] ?? [], ...$background['visible_objects']],
                'camera' => $cameras[$background['id']] ?? null,
            ], $source['backgrounds']),
            'revisions' => $revisions->map(static fn (Video3DEnvironment $row): array => [
                'id' => (string) $row->id, 'revision' => (int) $row->revision, 'status' => $row->status, 'stale' => $row->source_sha256 !== $source['source_sha256'] || $row->builder_version !== $source['builder_version'],
                'at' => $row->created_at?->format('d/m/Y H:i'),
            ])->all(),
        ];
    }

    /**
     * @return array{id: string, location: string, revision: int, status: string, views: array<string, array<string, mixed>>, cameras: array<string, array<string, mixed>>, spaces: array<string, array{min: list<float>, max: list<float>}>, names: array<string, string>, subject: ?array<string, float>, catalog: array<string, mixed>} one environment of the project with the set of each background as the 3D engine builds it, the camera of each where it has one and, where it has none, the space of its action, read only
     *
     * @throws RuntimeException when there is none, or it is not whole
     */
    public function document(string $projectId, string $environmentId): array
    {
        $environment = $this->environments->findForProject($projectId, $environmentId);

        if ($environment === null || ! in_array($environment->status, Video3DEnvironment::USABLE, true) || ! $environment->intact()) {
            throw new RuntimeException('Không có bản dựng 3D này trong dự án, hoặc bản đó không còn nguyên vẹn — tải lại trang.');
        }

        $manifest = $environment->manifest();
        $views = [];

        foreach (array_keys($manifest['backgrounds']) as $background) {
            $views[$background] = MotoEnvironmentBuilder::view($manifest, (string) $background);
        }

        return [
            'id' => (string) $environment->id,
            'location' => (string) $environment->location_key,
            'revision' => (int) $environment->revision,
            'status' => $environment->status,
            'views' => $views,
            'cameras' => $environment->cameras(),
            'spaces' => array_filter(array_map(static fn (array $state): ?array => $state['action_space'] ?? null, $manifest['backgrounds'])),
            'names' => $manifest['labels'],
            'subject' => $manifest['subject_size_m'],
            'catalog' => Moto3DEnvironmentCatalog::forEnvironment($manifest),
        ];
    }

    /** @return array<string, string> what each zone, part of the building and object of a place is called, by its id */
    private static function names(array $place): array
    {
        return [
            ...array_column($place['zones'], 'name', 'id'),
            ...array_map(static fn (string $kind): string => str_replace('_', ' ', $kind), array_column($place['set_design']['items'], 'kind', 'id')),
            ...array_column($place['set_design']['objects'], 'name', 'id'),
        ];
    }

    private static function live(Video3DEnvironment $environment): bool
    {
        return $environment->created_at !== null && $environment->created_at->copy()->addSeconds(self::BUILD_LEASE_SECONDS)->isFuture();
    }

    /** @return array{code: string, path: string, message: string, blocking: bool} a problem of the run itself, in the form the builder tells those of the plan */
    private static function issue(string $code, string $path, string $message): array
    {
        return ['code' => $code, 'path' => $path, 'message' => "{$path}: {$message}", 'blocking' => true];
    }
}
