<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Models\Video3DModel;
use App\Services\Video\Anchor\AnchorService;
use App\Services\Video\Location\LocationEnvironmentService;
use App\Services\Video\Location\LocationPageService;
use App\Video\Moto3D\Moto3DCoordinates;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * What the screen "Tạo Tài Sản 3D" shows (route video-projects.3d-assets), read only: the project heading, the sources and the
 * design of the motorcycle, and every revision of its 3D model. It makes nothing of its own: the model and where its exports stand
 * come from MotionReferenceModelBlockService::block(), which the screen "Tham chiếu 3D" shows too; the actions are the routes
 * video-projects.3d-model-*. Its tab "Môi trường" shows the floor plans of a Phase 5 set instead (environment()), which
 * LocationEnvironmentService reads.
 */
final class Video3DAssetScreenService
{
    /** @var list<PlanningStageName> the approved plans the sources of the model are checked against, read together with them */
    public const PLANS = [PlanningStageName::SHOTS, PlanningStageName::SCENES, PlanningStageName::LOCATIONS];

    /**
     * @param  Container  $container  makes the block service inside the read context, on the repositories that answer from it
     * @param  AnchorService  $anchorService  the project with its article and category in one joined query, and the approved sources preloaded in a fixed number of queries
     */
    public function __construct(
        private readonly Container $container,
        private readonly AnchorService $anchorService,
    ) {}

    /**
     * model: the block without its records; revisions: revision() of every record, newest first; current: the one the screen
     * opens on (current()).
     *
     * @return array{project: array{id: string, title: string, category: ?string}, model: array<string, mixed>, revisions: list<array<string, mixed>>, current: ?array<string, mixed>}
     *
     * @throws RuntimeException when the project does not exist
     */
    public function screen(string $projectId): array
    {
        $project = $this->anchorService->getProject($projectId, null) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $block = $this->anchorService->within(
            $this->anchorService->buildReadContext($project, null, self::PLANS),
            fn (): array => $this->container->make(MotionReferenceModelBlockService::class)->block($projectId),
        );
        $full = [];

        foreach (array_filter([$block['in_use'], $block['latest']], 'is_array') as $record) {
            $full[$record['id']] = $record;
        }

        $newest = $block['latest']['id'] ?? null;
        $revisions = array_map(
            static fn (array $record): array => self::revision($full[$record['id']] ?? $record, $record['id'] === $newest, $block['exports'][$record['id']] ?? null),
            $block['revisions'],
        );

        return [
            'project' => ['id' => (string) $project->id, 'title' => (string) $project->title, 'category' => $project->article?->category?->name],
            'model' => array_diff_key($block, array_flip(['in_use', 'latest', 'revisions', 'exports'])),
            'revisions' => $revisions,
            'current' => self::current($revisions),
        ];
    }

    /**
     * @param  ?string  $stageId  the Phase 5 run a link names
     * @param  ?string  $background  the background a link names
     * @return array{project: array{id: string, title: string, category: ?string}, environment: array<string, mixed>} environment: LocationEnvironmentService::tab() with open, the background the viewer starts on — the one named when the set has it, else the first of a place with a build, else the first
     *
     * @throws RuntimeException when the project does not exist
     */
    public function environment(string $projectId, ?string $stageId, ?string $background): array
    {
        $project = $this->anchorService->getProject($projectId, null) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $tab = $this->anchorService->within(
            $this->container->make(LocationPageService::class)->buildContext($project, $stageId),
            fn (): array => $this->container->make(LocationEnvironmentService::class)->tab($projectId, $stageId),
        );
        $places = collect($tab['layout']['places'] ?? []);
        $first = $places->first(static fn (array $place): bool => $place['environment_id'] !== null) ?? $places->first();
        $named = $background !== null && $places->flatMap(static fn (array $place): array => array_column($place['backgrounds'], 'id'))->contains($background);

        return [
            'project' => ['id' => (string) $project->id, 'title' => (string) $project->title, 'category' => $project->article?->category?->name],
            'environment' => $tab + ['open' => $named ? $background : ($first['backgrounds'][0]['id'] ?? null)],
        ];
    }

    /**
     * The record without its manifest, with: name; role in_use|proposed|history; viewable (it has a model to open); approvable (the
     * newest proposal, passed and on the sources of now) and blocked (the gate run now refuses it); problems; parts (part(), empty
     * for a record without manifest); issues; assumptions; template; files (the exported check views by name); glb ?{sha256, bytes, at}; export.
     *
     * @param  array<string, mixed>  $record  Video3DModelService::view(), with manifest and problems for the revision in use and the newest
     * @param  bool  $newest  whether no revision was built after it
     * @param  ?array{running: bool, last: ?string, at: ?int}  $export  where its background export stands, null when it was not read
     * @return array<string, mixed>
     */
    private static function revision(array $record, bool $newest, ?array $export): array
    {
        $manifest = (array) ($record['manifest'] ?? []);
        $build = (array) ($record['validation']['build'] ?? []);
        $problems = array_values(array_filter((array) ($record['problems'] ?? []), 'is_array'));
        $approvable = $newest && ! $record['selected'] && $record['status'] === Video3DModel::STATUS_PROPOSED && ! $record['stale'] && ($record['validation']['check']['ok'] ?? false) === true;
        $previews = (array) ($record['previews'] ?? []);
        $exported = is_string($record['glb_sha256']) && $record['glb_sha256'] !== '';

        return array_diff_key($record, array_flip(['manifest', 'validation', 'previews'])) + [
            'name' => 'v'.$record['revision'],
            'role' => match (true) {
                $record['selected'] => 'in_use',
                $newest => 'proposed',
                default => 'history',
            },
            'viewable' => is_string($record['model_sha256']) && $record['model_sha256'] !== '',
            'approvable' => $approvable,
            'blocked' => $approvable && $problems !== [],
            'problems' => $problems,
            'parts' => array_map(self::part(...), array_values(array_filter((array) ($manifest['parts'] ?? []), 'is_array'))),
            'issues' => array_values(array_filter((array) ($manifest['issues'] ?? []), 'is_array')),
            'assumptions' => array_values(array_filter((array) ($build['assumptions'] ?? []), 'is_array')),
            'template' => $build['template_version'] ?? null,
            'files' => $exported ? (array) ($previews['views'] ?? []) : [],
            'glb' => $exported ? ['sha256' => $record['glb_sha256'], 'bytes' => (int) ($previews['glb']['bytes'] ?? 0), 'at' => $previews['exported_at'] ?? null] : null,
            'export' => $export,
        ];
    }

    /**
     * @param  array<string, mixed>  $part  a part of a manifest
     * @return array{id: string, name: string, kind: string, built: bool, size_m: ?array{length: float, width: float, height: float}}
     */
    private static function part(array $part): array
    {
        return [
            'id' => (string) ($part['part_id'] ?? ''),
            'name' => (string) ($part['name'] ?? ''),
            'kind' => (string) ($part['kind'] ?? ''),
            'built' => ($part['present'] ?? false) === true && ($part['generator'] ?? null) !== null,
            'size_m' => Moto3DCoordinates::overallSizeM([$part['extent_mm'] ?? null]),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $revisions  revision(), newest first
     * @return ?array<string, mixed> the revision the screen opens on: the proposal waiting for a decision, else the one in use, else the newest with a model to open, else the newest; null when none was built
     */
    private static function current(array $revisions): ?array
    {
        $first = static fn (string $flag): ?array => array_values(array_filter($revisions, static fn (array $revision): bool => $revision[$flag] === true))[0] ?? null;

        return $first('approvable') ?? $first('selected') ?? $first('viewable') ?? $revisions[0] ?? null;
    }
}
