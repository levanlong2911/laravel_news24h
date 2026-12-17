<?php

namespace App\Repositories\Eloquent;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\Video3DShotPlan;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Services\Video\MotoClipRenderService;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\Video\SceneClipDispatchService;
use App\Video\Render\Video\SceneShotFactory;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class Video3DShotPlanRepository extends BaseRepository implements Video3DShotPlanRepositoryInterface
{
    use SelectableRevisionRepository;

    /** @var list<string> the rows that number their revisions and select one together */
    private const SCOPE = ['project_id', 'shot_id'];

    /** @var list<string> the execution of a revision: written by createRevision() only, never on a row that exists */
    private const EXECUTION_COLUMNS = ['execution_json', 'execution_sha256'];

    public function getModel(): string
    {
        return Video3DShotPlan::class;
    }

    public function findOrFail(string $id): Video3DShotPlan
    {
        return $this->model->newQuery()->findOrFail($id);
    }

    public function findForProject(string $projectId, ?string $id): ?Video3DShotPlan
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->first();
    }

    public function lockRecord(string $id): ?Video3DShotPlan
    {
        return $this->model->newQuery()->whereKey($id)->lockForUpdate()->first();
    }

    public function nextRevision(string $projectId, string $shotId): int
    {
        return $this->nextRevisionIn($projectId, ['project_id' => $projectId, 'shot_id' => $shotId]);
    }

    public function createRevision(array $attributes): Video3DShotPlan
    {
        if (! isset($attributes['model_id']) || (string) $attributes['model_id'] === '') {
            throw new InvalidArgumentException('A new revision needs model_id.');
        }

        self::refuseUnpinnedExecution($attributes);

        return $this->createRevisionIn(self::SCOPE, $attributes);
    }

    public function codeBuild(string $projectId, string $shotId, string $planningKey): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)
            ->whereIn('status', [Video3DShotPlan::STATUS_PROPOSED, Video3DShotPlan::STATUS_APPROVED])
            ->where('validation_json->build->method', 'code')
            ->where('validation_json->build->planning_key', $planningKey)->orderByDesc('revision')->first();
    }

    public function codeOperation(string $projectId, string $operationId): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->where('validation_json->build->method', 'code')
            ->whereJsonContains('validation_json->build->operation_ids', $operationId)->orderByDesc('revision')->first();
    }

    public function latestOfShot(string $projectId, string $shotId): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)->orderByDesc('revision')->first();
    }

    public function shotPlansOfShot(string $projectId, string $shotId, array $columns = ['*']): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)->orderByDesc('revision')->get($columns);
    }

    public function shotPlanHistory(string $projectId, string $shotId): Collection
    {
        return $this->shotPlansOfShot($projectId, $shotId, [
            'id', 'project_id', 'shot_id', 'revision', 'model_id', 'status', 'is_selected', 'lock_version', 'plan_sha256', 'execution_sha256',
            'source_fingerprint', 'based_on_id', 'feedback', 'stage_id', 'approved_by', 'approved_at', 'created_at',
            DB::raw("JSON_REMOVE(validation_json, '$.execution', '$.build.warnings', '$.build.bindings') AS validation_json"),
        ]);
    }

    public function selectedShotPlansOfProject(string $projectId): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('is_selected', true)->orderBy('shot_id')->get();
    }

    public function motionReferenceRows(string $projectId): array
    {
        $rows = DB::select(<<<'SQL'
            WITH approved AS (
                SELECT q.id,
                    JSON_EXTRACT(q.metadata_json, CONCAT('$.moto_clip_inputs."', s.id, '"')) AS inputs,
                    JSON_EXTRACT(s.output_json, '$.derived.shots') AS shots,
                    JSON_OBJECT(
                        'title', q.title,
                        'release', JSON_VALUE(q.metadata_json, '$.moto_pipeline_release'),
                        'shots_selection', JSON_EXTRACT(q.metadata_json, '$.shots_selection'),
                        'scenes_selection', JSON_EXTRACT(q.metadata_json, '$.scenes_selection'),
                        'stage_id', s.id,
                        'stage_hash', JSON_VALUE(s.output_json, '$.content_hash'),
                        'stage_scenes', JSON_EXTRACT(s.input_json, '$._meta.source.scenes'),
                        'plan', JSON_OBJECT(
                            'version', JSON_VALUE(s.output_json, '$.derived.version'),
                            'format', JSON_VALUE(s.output_json, '$.derived.format'),
                            'film', JSON_OBJECT('fps', JSON_EXTRACT(s.output_json, '$.derived.film.fps'), 'aspect_ratio', JSON_VALUE(s.output_json, '$.derived.film.aspect_ratio'))
                        )
                    ) AS project
                FROM video_projects q
                LEFT JOIN video_planning_stages s ON s.id = JSON_VALUE(q.metadata_json, '$.shots_selection.stage_id') AND s.project_id = q.id AND s.stage = ? AND s.status = ?
                    AND JSON_VALUE(s.input_json, '$.orphan_of_stage_id') IS NULL
                WHERE q.id = ?
            ), ranked AS (
                SELECT r.id, n.id AS plan_id, ROW_NUMBER() OVER (PARTITION BY n.id, r.execution_status = ? ORDER BY r.created_at DESC, r.attempt_no DESC) AS place
                FROM video_3d_shot_plans n
                JOIN video_sessions e ON e.project_id = n.project_id
                JOIN video_shots v ON v.session_id = e.id AND v.shot_code = n.shot_id AND v.shot_type = ? AND v.kind = ?
                JOIN video_renders c ON c.shot_id = v.id AND c.execution_purpose = ? AND c.owner_deleted_at IS NULL AND c.created_at >= n.created_at
                JOIN video_renders r ON r.id = c.id
                WHERE n.project_id = ? AND n.is_selected = 1
                    AND JSON_VALUE(r.render_request_json, '$.plan.id') = n.id AND JSON_VALUE(r.render_request_json, '$.plan.sha256') = n.plan_sha256
                    AND IF(r.execution_status = ?, JSON_LENGTH(r.artifact_manifest, '$.artifacts[0]') > 0, ? NOT IN (r.execution_status, COALESCE(r.failure_code, '')))
            )
            SELECT IF(COALESCE(x.position, 1) = 1, p.project, NULL) AS project, x.*,
                JSON_EXTRACT(p.inputs, CONCAT('$."', x.shot_id, '"')) AS clip_input,
                pl.id AS plan_id, pl.revision AS plan_revision, pl.status AS plan_status, pl.is_selected, pl.plan_sha256,
                JSON_OBJECT(
                    'shot_id', JSON_VALUE(pl.plan_json, '$.shot_id'),
                    'model_id', JSON_VALUE(pl.plan_json, '$.model_id'),
                    'model_sha256', JSON_VALUE(pl.plan_json, '$.model_sha256'),
                    'output', JSON_EXTRACT(pl.plan_json, '$.output'),
                    'sources', JSON_OBJECT('shot_token', JSON_EXTRACT(pl.plan_json, '$.sources.shot_token'))
                ) AS plan_json,
                JSON_OBJECT(
                    'build', JSON_OBJECT('warnings', (
                        SELECT JSON_ARRAYAGG(JSON_OBJECT('code', w.code, 'severity', w.severity, 'binding_id', w.binding_id, 'path', w.path))
                        FROM JSON_TABLE(pl.validation_json, '$.build.warnings[*]' COLUMNS (
                            code VARCHAR(100) PATH '$.code', severity VARCHAR(20) PATH '$.severity', binding_id VARCHAR(100) PATH '$.binding_id', path VARCHAR(255) PATH '$.path'
                        )) w
                    )),
                    'execution', JSON_OBJECT('policy', JSON_OBJECT('mode', JSON_VALUE(pl.validation_json, '$.execution.policy.mode')), 'gate', JSON_OBJECT('problems', (
                        SELECT JSON_ARRAYAGG(JSON_OBJECT('code', g.code, 'severity', g.severity, 'binding_id', g.binding_id, 'path', g.path))
                        FROM JSON_TABLE(pl.validation_json, '$.execution.gate.problems[*]' COLUMNS (
                            code VARCHAR(100) PATH '$.code', severity VARCHAR(20) PATH '$.severity', binding_id VARCHAR(100) PATH '$.binding_id', path VARCHAR(255) PATH '$.path'
                        )) g
                    )))
                ) AS validation_json,
                m.id AS model_id, m.revision AS model_revision, m.status AS model_status, m.model_sha256, LENGTH(m.manifest_json) > 4 AS model_has_manifest,
                (
                    SELECT JSON_ARRAYAGG(JSON_OBJECT(
                        'id', r.id, 'execution_status', r.execution_status, 'failure_code', r.failure_code, 'failure_message', r.failure_message, 'created_at', r.created_at,
                        'render_request_json', CONCAT(JSON_OBJECT('plan', JSON_OBJECT('id', pl.id, 'revision', pl.revision, 'sha256', pl.plan_sha256))),
                        'provider_last_poll_response_json', CONCAT(JSON_REMOVE(r.provider_last_poll_response_json, '$.report', '$.log', '$.seek_check')),
                        'artifact_manifest', CONCAT(JSON_OBJECT('artifacts', JSON_ARRAY(JSON_REMOVE(JSON_EXTRACT(r.artifact_manifest, '$.artifacts[0]'), '$.media_check'))))
                    ) ORDER BY r.created_at DESC, r.attempt_no DESC)
                    FROM ranked k
                    JOIN video_renders r ON r.id = k.id
                    WHERE k.plan_id = pl.id AND (k.place = 1 OR k.id = JSON_VALUE(p.inputs, CONCAT('$."', x.shot_id, '".source_3d_render_id')))
                ) AS exports
            FROM approved p
            LEFT JOIN JSON_TABLE(p.shots, '$[*]' COLUMNS (
                position FOR ORDINALITY,
                shot_id VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.id',
                scene_id VARCHAR(50) PATH '$.scene',
                purpose TEXT PATH '$.purpose',
                film_start_ms INT PATH '$.timeline.film_start_ms',
                film_duration_ms INT PATH '$.timeline.duration_ms',
                used_start_ms INT PATH '$.used_start_ms',
                used_duration_ms INT PATH '$.used_duration_ms',
                render_duration_ms INT PATH '$.render_duration_ms'
            )) x ON TRUE
            LEFT JOIN video_3d_shot_plans pl ON pl.id = (
                SELECT n.id FROM video_3d_shot_plans n
                WHERE n.project_id = p.id AND n.shot_id = x.shot_id
                ORDER BY n.is_selected DESC, n.revision DESC
                LIMIT 1
            )
            LEFT JOIN video_3d_models m ON m.id = pl.model_id AND m.project_id = p.id
            ORDER BY x.position
            SQL, [
            PlanningStageName::SHOTS->value,
            VideoPlanningStageStatus::SUCCEEDED->value,
            $projectId,
            RenderStatus::SUCCEEDED->value,
            MotoClipRenderService::SHOT_TYPE,
            SceneShotFactory::KIND,
            SceneClipDispatchService::PURPOSE_MOTION_REFERENCE,
            $projectId,
            RenderStatus::SUCCEEDED->value,
            RenderStatus::CANCELLED->value,
        ]);

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    public function shotPlansOfModel(string $modelId, array $columns = ['*']): Collection
    {
        return $this->model->newQuery()->where('model_id', $modelId)->orderBy('shot_id')->orderByDesc('revision')->get($columns);
    }

    public function select(string $id, int $expectedLockVersion, array $attributes = [], array $replacedAttributes = []): Video3DShotPlan
    {
        self::refuseExecution($attributes);
        self::refuseExecution($replacedAttributes);

        return $this->selectIn(self::SCOPE, $id, $expectedLockVersion, $attributes, $replacedAttributes);
    }

    public function markStale(array $ids): int
    {
        return $this->markStaleRows($ids, Video3DShotPlan::STALEABLE_STATUSES, Video3DShotPlan::STATUS_STALE);
    }

    public function saveRecord(Video3DShotPlan $record, array $attributes): Video3DShotPlan
    {
        self::refuseExecution($attributes);

        return $this->saveRevisionRecord($record, $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes  the attributes of a new revision
     *
     * @throws InvalidArgumentException when the revision has an execution that is not the one of this row: execution_json without execution_sha256 or the other way round; a hash that is not the bare hex of the hash of the document (CanonicalJson of it typed by its schema, after its pins were set); or a document whose project_id, shot_id, pins.plan_id (the id given for the row), pins.plan_sha256 (sha256: and plan_sha256) or pins.model_id is not the row's
     */
    private static function refuseUnpinnedExecution(array $attributes): void
    {
        $document = $attributes['execution_json'] ?? null;
        $hash = $attributes['execution_sha256'] ?? null;

        if ($document === null && $hash === null) {
            return;
        }

        if ($document === null || $hash === null) {
            throw new InvalidArgumentException('execution_json and execution_sha256 are written together or not at all.');
        }

        if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new InvalidArgumentException('execution_sha256 is the bare hex of the hash (64 lowercase hex characters, without sha256:).');
        }

        $document = is_object($document) ? json_decode(Moto3DStructure::encode($document), true) : $document;

        if (! is_array($document)) {
            throw new InvalidArgumentException('execution_json is a document.');
        }

        $pinned = [
            'project_id' => [(string) ($attributes['project_id'] ?? ''), '/project_id'],
            'shot_id' => [(string) ($attributes['shot_id'] ?? ''), '/shot_id'],
            'id' => [(string) ($attributes['id'] ?? ''), '/pins/plan_id'],
            'plan_sha256' => ['sha256:'.($attributes['plan_sha256'] ?? ''), '/pins/plan_sha256'],
            'model_id' => [(string) $attributes['model_id'], '/pins/model_id'],
        ];

        foreach ($pinned as $column => [$expected, $pointer]) {
            [, $actual] = Moto3DStructure::at($document, $pointer);

            if (! is_string($actual) || strtolower($actual) !== strtolower($expected)) {
                throw new InvalidArgumentException("execution_json {$pointer} is not the {$column} of the revision it is written with: give id, set the pins, then hash.");
            }
        }

        if (! hash_equals(CanonicalJson::hash(Moto3DStructure::execution($document)), 'sha256:'.$hash)) {
            throw new InvalidArgumentException('execution_sha256 is not the hash of execution_json.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException when execution_json or execution_sha256 is given: the execution of a revision is written with the revision, never after
     */
    private static function refuseExecution(array $attributes): void
    {
        $given = array_intersect(array_keys($attributes), self::EXECUTION_COLUMNS);

        if ($given !== []) {
            throw new InvalidArgumentException(implode(', ', $given).' is written with a new revision only.');
        }
    }
}
