<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Video3DModel;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Video\Moto3D\Moto3DCoordinates;
use App\Video\Moto3D\Moto3DModelCheck;
use App\Video\Moto3D\Moto3DModelDraft;
use App\Video\Moto3D\Moto3DPartGeometryBindings;
use App\Video\Moto3D\Moto3DProceduralModelBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The 3D model of the approved motorcycle (Moto3DModel@1.1.0, 1.0.0 for a revision built before). A local procedural builder fills a source-constrained
 * draft with versioned templates; no model is called and nothing is paid. A person approves a revision, which comes into
 * use by an exact id under a version check. A revision whose sources changed is marked "cần cập nhật" and its approved
 * history stays.
 */
final class Video3DModelService
{
    /** @var list<string> the finishes of Moto3DModel@1.1.0 the engine draws with a texture (public/assets/js/moto3d/finishes.js) */
    private const TEXTURED = ['powder', 'cast', 'brushed', 'leather', 'rubber', 'tread'];

    public function __construct(
        private readonly Video3DModelRepositoryInterface $models,
        private readonly Video3DShotPlanRepositoryInterface $plans,
        private readonly Video3DSourceService $sources,
        private readonly Video3DTaskSupport $support,
        private readonly Moto3DPartGeometryBindings $geometryBindings,
    ) {}

    /**
     * @return array<string, mixed> what the block "Mô hình Moto 3D" shows; reading it writes nothing and calls no model:
     *                              supported, error, sources {ready, missing, gaps, model_sheet, parts_detail, sources, images, source_fingerprint},
     *                              design ?{name ?string, concept ?string} (motorcycle of the approved design),
     *                              in_use ?record (with manifest), latest ?record (with manifest), revisions list<record>,
     *                              can_build_from_design bool, build_problems list<string>, operation_id string
     */
    public function panel(string $projectId): array
    {
        try {
            $offline = Video3DTaskSupport::offline();

            if ($offline !== null) {
                throw new RuntimeException($offline);
            }

            $this->support->workflow($projectId);
        } catch (RuntimeException $e) {
            return ['supported' => false, 'error' => $e->getMessage(), 'sources' => null, 'design' => null, 'in_use' => null, 'latest' => null, 'revisions' => [], 'can_build_from_design' => false, 'build_problems' => [], 'operation_id' => (string) Str::uuid()];
        }

        $sources = $this->sources->forModel($projectId);
        $buildProblems = $sources['ready'] ? [] : $sources['missing'];
        if ($sources['ready']) {
            try {
                $draft = Moto3DModelDraft::build($projectId, 1, $sources['design']['data'], $sources['sources'], $sources['source_fingerprint']);
                $bindingCatalog = $this->geometryBindings->catalog();
                $preview = Moto3DProceduralModelBuilder::build($draft, $sources['design']['data'], $bindingCatalog);
                $buildProblems = $preview['check']['errors'];
            } catch (RuntimeException|\InvalidArgumentException $e) {
                $buildProblems[] = $e->getMessage();
            }
        }
        $fingerprint = $sources['source_fingerprint'];
        $view = fn (Video3DModel $record, bool $manifest): array => self::view($record, $fingerprint, $manifest);
        $revisions = $this->models->revisionsOfProject($projectId);
        $inUse = $revisions->firstWhere('is_selected', true);
        $motorcycle = (array) ($sources['design']['data']['motorcycle'] ?? []);

        return [
            'supported' => true,
            'error' => null,
            'sources' => array_intersect_key($sources, array_flip(['ready', 'missing', 'gaps', 'model_sheet', 'parts_detail', 'sources', 'images', 'source_fingerprint'])),
            'design' => ['name' => is_string($motorcycle['name'] ?? null) ? $motorcycle['name'] : null, 'concept' => is_string($motorcycle['concept'] ?? null) ? $motorcycle['concept'] : null],
            'in_use' => $shown = $inUse === null ? null : $view($inUse, true),
            'latest' => match (true) {
                $revisions->first() === null => null,
                $shown !== null && $shown['id'] === (string) $revisions->first()->id => $shown,
                default => $view($revisions->first(), true),
            },
            'revisions' => $revisions->map(static fn (Video3DModel $record): array => $view($record, false))->values()->all(),
            'can_build_from_design' => $buildProblems === [],
            'build_problems' => $buildProblems,
            'operation_id' => (string) Str::uuid(),
        ];
    }

    /** Build JSON locally. Geometry is calculated outside the transaction; allocation and deduplication share the project lock. */
    public function buildFromDesign(string $projectId, string $operationId, ?string $actorId = null): Video3DModel
    {
        if (($offline = Video3DTaskSupport::offline()) !== null) { throw new RuntimeException($offline); }
        if (! Str::isUuid($operationId)) { throw new RuntimeException('Thiếu mã thao tác hợp lệ.'); }
        $this->support->workflow($projectId);
        $sources = $this->sources->forModel($projectId);
        if (! $sources['ready']) { throw new RuntimeException(implode(' ', $sources['missing'])); }
        $draft = Moto3DModelDraft::build($projectId, 1, $sources['design']['data'], $sources['sources'], $sources['source_fingerprint']);
        $bindingCatalog = $this->geometryBindings->catalog();
        $built = Moto3DProceduralModelBuilder::build($draft, $sources['design']['data'], $bindingCatalog);
        if (! $built['check']['ok']) {
            throw new RuntimeException('Chưa dựng được model: '.implode(' | ', $built['check']['errors']));
        }

        return DB::transaction(function () use ($projectId, $operationId, $actorId, $sources, $draft, $built, $bindingCatalog): Video3DModel {
            $revision = $this->models->nextRevision($projectId); // Holds the project FOR UPDATE through commit.
            $current = $this->sources->forModel($projectId);
            if (! $current['ready'] || ! hash_equals($sources['source_fingerprint'], (string) $current['source_fingerprint'])) {
                throw new RuntimeException('Nguồn đã đổi trong lúc dựng — tải lại khối và dựng từ nguồn hiện hành.', 409);
            }
            if (! hash_equals($bindingCatalog['sha256'], $this->geometryBindings->catalog()['sha256'])) {
                throw new RuntimeException('Danh mục binding hình học 3D đã đổi trong lúc dựng — tải lại khối và dựng từ danh mục hiện hành.', 409);
            }
            $previous = $this->models->proceduralOperation($projectId, $operationId);
            if ($previous !== null && ($previous->validation_json['build']['build_key'] ?? null) !== $built['build']['build_key']) {
                throw new RuntimeException('Mã thao tác này thuộc nguồn hoặc template trước — tải lại khối rồi dựng bản mới.', 409);
            }
            $cached = $previous ?? $this->models->proceduralBuild($projectId, $built['build']['build_key']);
            if ($cached !== null) {
                $this->assertProceduralRevision($cached, $sources);
                if (! in_array($cached->status, [Video3DModel::STATUS_PROPOSED, Video3DModel::STATUS_APPROVED], true)) {
                    throw new RuntimeException('Lượt dựng này đã hết hiệu lực — tải lại khối để gửi thao tác mới.', 409);
                }
                // Remember a second operation that reused this build, so its later retries cannot change inputs either.
                $validation = $cached->validation_json;
                $operations = $validation['build']['operation_ids'] ?? [$validation['build']['operation_id']];
                if (! in_array($operationId, $operations, true)) {
                    $validation['build']['operation_ids'] = [...$operations, $operationId];
                    $manifest = $cached->manifest_json;
                    $manifest['validation'] = $validation;
                    $this->models->saveRecord($cached, ['validation_json' => $validation, 'manifest_json' => $manifest]);
                }
                return $cached;
            }
            // Eloquent's array cast writes JSON without PRESERVE_ZERO_FRACTION. Hash that same numeric representation.
            $document = json_decode(json_encode($built['document'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $document['revision'] = $revision;
            $context = Moto3DProceduralModelBuilder::context($draft);
            $context['fixed']['values']['/revision'] = $revision;
            $check = Moto3DModelCheck::procedural($document, $context);
            if (! $check['ok']) { throw new RuntimeException(implode(' | ', $check['errors'])); }
            $hash = Moto3DModelDraft::hash($document);
            $validation = ['check' => $check, 'draft_version' => Moto3DModelDraft::DRAFT_VERSION, 'gaps' => $draft['gaps'], 'model_sha256' => $hash, 'build' => $built['build'] + ['operation_id' => $operationId, 'operation_ids' => [$operationId]]];
            $document['validation'] = $validation;
            return $this->models->createRevision([
                'project_id' => $projectId, 'status' => Video3DModel::STATUS_PROPOSED,
                'schema_version' => $document['schema_version'], 'manifest_json' => $document,
                'model_sha256' => substr($hash, 7), 'source_fingerprint' => $sources['source_fingerprint'],
                'sources_json' => $sources['sources'], 'stage_id' => null, 'validation_json' => $validation,
                'created_by' => $actorId !== null && Str::isUuid($actorId) ? $actorId : null,
            ]);
        });
    }

    /** Rebuild the source constraints, not the geometry: an older template remains reviewable while its sources hold. */
    private function assertProceduralRevision(Video3DModel $record, array $sources): void
    {
        $document = (array) $record->manifest_json;
        $draft = Moto3DModelDraft::build((string) $record->project_id, (int) $record->revision, $sources['design']['data'], $sources['sources'], $sources['source_fingerprint'], (string) $record->schema_version);
        $check = Moto3DModelCheck::procedural($document, Moto3DProceduralModelBuilder::context($draft));
        if (($record->validation_json['check']['ok'] ?? false) !== true || ! $check['ok'] || ! hash_equals('sha256:'.$record->model_sha256, Moto3DModelDraft::hash($document))) {
            throw new RuntimeException('Bản procedural không còn khớp nguồn, hash hoặc hợp đồng kiểm: '.implode(' | ', $check['errors']));
        }
    }

    /**
     * Brings a proposed revision into use. The approved revision before it stays in the history as superseded, and every
     * 3D shot plan built on another revision becomes "cần cập nhật".
     *
     * @param  int  $expectedLockVersion  lock_version of the revision as the page showed it
     *
     * @throws RuntimeException when the revision is not a passed proposal of the project or its sources changed; when the gate run again now on its manifest (Video3DTaskSupport::modelProblems(), the one its block shows) finds a problem the check stored with the proposal did not, with the problems by rule and path, and nothing is selected; code 409 when the page is out of date
     */
    public function approve(string $projectId, string $modelId, int $expectedLockVersion, ?string $actorId = null): Video3DModel
    {
        if (($offline = Video3DTaskSupport::offline()) !== null) {
            throw new RuntimeException($offline);
        }

        $record =$this->models->findForProject($projectId, $modelId) ?? throw new RuntimeException('Mô hình Moto 3D này không thuộc dự án.');

        if ($record->status !== Video3DModel::STATUS_PROPOSED) {
            throw new RuntimeException('Chỉ duyệt được bản đề xuất đang chờ duyệt — bản này đang ở trạng thái '.$record->status.'.');
        }

        if (($record->validation_json['check']['ok'] ?? false) !== true || ! is_array($record->manifest_json)) {
            throw new RuntimeException('Bản này chưa đạt kiểm cấu trúc — không duyệt được.');
        }

        $current = $this->sources->forModel($projectId);

        if (! $current['ready'] || ! hash_equals((string) $current['source_fingerprint'], (string) $record->source_fingerprint)) {
            $this->models->markStale([(string) $record->id]);

            throw new RuntimeException('Nguồn của bản này đã đổi sau khi dựng — bản được đánh dấu cần cập nhật; tạo lại mô hình. '.implode(' ', $current['missing']));
        }

        if (($problems = Video3DTaskSupport::modelProblems($record->manifest_json)) !== []) {
            throw new RuntimeException('Mô hình Moto 3D bản '.$record->revision.' không qua kiểm hợp đồng dữ liệu chạy lại lúc duyệt — '.Video3DTaskSupport::problemText($problems).' — chưa duyệt, mô hình đang dùng không đổi; tạo lại mô hình 3D.');
        }

        if (($record->validation_json['build']['mode'] ?? null) === 'procedural') {
            $this->assertProceduralRevision($record, $current);
        }

        $selected = $this->models->select((string) $record->id, $expectedLockVersion, ['status' => Video3DModel::STATUS_APPROVED, 'approved_by' => $actorId, 'approved_at' => now()], ['status' => Video3DModel::STATUS_SUPERSEDED]);
        $others = [];

        foreach ($this->models->revisionsOfProject($projectId, ['id']) as $revision) {
            if ((string) $revision->id !== (string) $selected->id) {
                $others = [...$others, ...$this->plans->shotPlansOfModel((string) $revision->id, ['id'])->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all()];
            }
        }

        if ($others !== []) {
            $this->plans->markStale($others);
        }

        return $selected;
    }

    /**
     * @return int the revisions of the project, proposed or approved, whose sources are no longer the approved ones, now marked "cần cập nhật"
     */
    public function markStale(string $projectId): int
    {
        if (Video3DTaskSupport::offline() !== null) {
            return 0;
        }

        $current =$this->sources->forModel($projectId);
        $ids = [];

        foreach ($this->models->revisionsOfProject($projectId) as $record) {
            if (in_array($record->status, Video3DModel::STALEABLE_STATUSES, true) && (! $current['ready'] || ! hash_equals((string) $current['source_fingerprint'], (string) $record->source_fingerprint))) {
                $ids[] = (string) $record->id;
            }
        }

        return $ids === [] ? 0 : $this->models->markStale($ids);
    }

    /**
     * @param  ?string  $fingerprint  the fingerprint of the sources now, null when they are not all approved
     * @return array<string, mixed> a revision as the screen shows it: id, revision, status, stale, selected, lock_version, model_sha256, source_fingerprint, based_on_id, feedback, stage_id, validation, glb_path, glb_sha256, previews, approved_by, approved_at, created_at, summary (summary() of its manifest), and, when the manifest is asked, manifest with problems: what the gate before a preview or an export finds in it (Video3DTaskSupport::modelProblems()), empty when it passes. manifest is the document as PHP arrays, for PHP and the Blade part to read; a JSON answer writes it out through Moto3DStructure::runtime(), never as it is
     */
    public static function view(Video3DModel $record, ?string $fingerprint, bool $manifest): array
    {
        return [
            'id' => (string) $record->id,
            'revision' => (int) $record->revision,
            'status' => (string) $record->status,
            'stale' => $record->status === Video3DModel::STATUS_STALE || ($fingerprint === null || ! hash_equals($fingerprint, (string) $record->source_fingerprint)) && in_array($record->status, Video3DModel::STALEABLE_STATUSES, true),
            'selected' => (bool) $record->is_selected,
            'lock_version' => (int) $record->lock_version,
            'model_sha256' => $record->model_sha256,
            'source_fingerprint' => $record->source_fingerprint,
            'based_on_id' => $record->based_on_id,
            'feedback' => $record->feedback,
            'stage_id' => $record->stage_id,
            'validation' => $record->validation_json,
            'glb_path' => $record->glb_path,
            'glb_sha256' => $record->glb_sha256,
            'previews' => $record->previews_json,
            'approved_by' => $record->approved_by,
            'approved_at' => $record->approved_at?->toDateTimeString(),
            'created_at' => $record->created_at?->toDateTimeString(),
            'summary' => self::summary($record->manifest_json),
        ] + ($manifest ? ['manifest' => $record->manifest_json, 'problems' => Video3DTaskSupport::modelProblems($record->manifest_json)] : []);
    }

    /**
     * Over the parts present in the default configuration: their count, their materials and those of their pieces grouped by
     * colour, roughness, metalness, label and finish with the part ids of each, how many finishes among them carry a texture
     * drawn by code (TEXTURED), and the overall size (Moto3DCoordinates::overallSizeM()).
     *
     * @param  mixed  $manifest  manifest_json of a revision
     * @return array{parts: int, materials: list<array{color: ?string, roughness: mixed, metalness: mixed, label: ?string, finish: ?string, parts: list<string>}>, textures: int, size_m: ?array{length: float, width: float, height: float}}
     */
    private static function summary(mixed $manifest): array
    {
        $parts = array_values(array_filter((array) (is_array($manifest) ? ($manifest['parts'] ?? []) : []), static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? true) !== false));
        $materials = [];

        foreach ($parts as $part) {
            $id = (string) ($part['part_id'] ?? '');

            foreach ([$part['material'] ?? null, ...self::pieceMaterials($part['generator'] ?? null)] as $material) {
                $material = is_array($material) ? $material : [];
                $text = static fn (string $name): ?string => is_string($material[$name] ?? null) ? $material[$name] : null;
                $entry = ['color' => $text('color'), 'roughness' => $material['roughness'] ?? null, 'metalness' => $material['metalness'] ?? null, 'label' => $text('label'), 'finish' => $text('finish')];
                $key = json_encode($entry);
                $materials[$key] ??= $entry + ['parts' => []];

                if (! in_array($id, $materials[$key]['parts'], true)) {
                    $materials[$key]['parts'][] = $id;
                }
            }
        }

        return [
            'parts' => count($parts),
            'materials' => array_values($materials),
            'textures' => count(array_intersect(self::TEXTURED, array_column($materials, 'finish'))),
            'size_m' => Moto3DCoordinates::overallSizeM(array_map(static fn (array $part): mixed => $part['extent_mm'] ?? null, $parts)),
        ];
    }

    /** @return list<array<string, mixed>> the materials the pieces of a generator carry, at any depth */
    private static function pieceMaterials(mixed $generator): array
    {
        $found = [];

        foreach (is_array($generator) ? (array) ($generator['params']['children'] ?? []) : [] as $child) {
            if (is_array($child)) {
                $found = [...$found, ...(is_array($child['material'] ?? null) ? [$child['material']] : []), ...self::pieceMaterials($child['generator'] ?? null)];
            }
        }

        return $found;
    }
}
