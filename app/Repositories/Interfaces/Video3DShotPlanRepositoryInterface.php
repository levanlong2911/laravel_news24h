<?php

namespace App\Repositories\Interfaces;

use App\Models\Video3DShotPlan;
use Illuminate\Support\Collection;

interface Video3DShotPlanRepositoryInterface extends RepositoryInterface
{
    /**
     * @param  string  $id
     * @return Video3DShotPlan the plan, of any project
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findOrFail(string $id): Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  ?string  $id  null still runs the lookup (id is null)
     * @return ?Video3DShotPlan the plan when it belongs to the project
     */
    public function findForProject(string $projectId, ?string $id): ?Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  ?string  $id
     * @return Video3DShotPlan the plan when it belongs to the project
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findForProjectOrFail(string $projectId, ?string $id): Video3DShotPlan;

    /**
     * @param  string  $id
     * @return ?Video3DShotPlan the plan locked FOR UPDATE; call inside the caller's transaction
     */
    public function lockRecord(string $id): ?Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  string  $shotId  the id of the shot in the approved shot plan (SCnn_SHnn)
     * @return int the revision number a new plan of the shot takes; the project row is held FOR UPDATE, so call inside the caller's transaction
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the project does not exist
     */
    public function nextRevision(string $projectId, string $shotId): int;

    /**
     * @param  array<string, mixed>  $attributes  force filled, project_id, shot_id and model_id required; revision is the next of the shot whatever is given; is_selected, selected_at and lock_version are refused; id may be given (an ordered uuid), so a document can pin the row before it is written. execution_json (the execution document as PHP arrays) and execution_sha256 (the bare hex of its hash, never with the sha256: prefix) come together or not at all, and this is the only moment a revision gets its execution: the document must pin this row (project_id, shot_id, pins.plan_id = id, pins.plan_sha256 = sha256: and plan_sha256, pins.model_id = model_id) and execution_sha256 must be the hex of CanonicalJson::hash(Moto3DStructure::execution(document))
     * @return Video3DShotPlan the new plan read again from the table, not in use, made in its own transaction (a savepoint inside the caller's)
     *
     * @throws \InvalidArgumentException when a required column is missing, a selection column is given, or the execution is not pinned to this row and hashed as above: nothing is written
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the project does not exist
     */
    public function createRevision(array $attributes): Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  string  $shotId
     * @param  string  $planningKey  validation_json.build.planning_key of a plan the code planner made (Moto3DShotPlanner)
     * @return ?Video3DShotPlan the newest proposed or approved plan of the shot the code planner made under that key, null when there is none: what a code build of the same planning key reuses
     */
    public function codeBuild(string $projectId, string $shotId, string $planningKey): ?Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  string  $operationId  the uuid of a click on a code build
     * @return ?Video3DShotPlan the plan of any status the code planner made or reused for that operation (validation_json.build.operation_ids), null when it has none: a retry of the click returns it
     */
    public function codeOperation(string $projectId, string $operationId): ?Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  string  $shotId
     * @return ?Video3DShotPlan the newest plan of the shot, of any status
     */
    public function latestOfShot(string $projectId, string $shotId): ?Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  string  $shotId
     * @return ?Video3DShotPlan the plan of the shot in use (is_selected), whatever its status — a stale one included
     */
    public function selectedShotPlan(string $projectId, string $shotId): ?Video3DShotPlan;

    /**
     * @param  string  $projectId
     * @param  string  $shotId
     * @param  list<string>  $columns
     * @return Collection<int, Video3DShotPlan> every plan of the shot, newest first
     */
    public function shotPlansOfShot(string $projectId, string $shotId, array $columns = ['*']): Collection;

    /**
     * @param  string  $projectId
     * @return Collection<int, Video3DShotPlan> the plan in use of every shot of the project that has one, by shot id
     */
    public function selectedShotPlansOfProject(string $projectId): Collection;

    /**
     * @param  string  $modelId
     * @param  list<string>  $columns
     * @return Collection<int, Video3DShotPlan> every plan built on that 3D model revision, by shot id then newest first
     */
    public function shotPlansOfModel(string $modelId, array $columns = ['*']): Collection;

    /**
     * @param  string  $id
     * @param  int  $expectedLockVersion  lock_version of the plan as the page showed it
     * @param  array<string, mixed>  $attributes  written on the plan as it comes into use (e.g. status approved, approved_by, approved_at)
     * @param  array<string, mixed>  $replacedAttributes  written on the plan it replaces, if any (e.g. status superseded)
     * @return Video3DShotPlan the plan now in use for its shot. In one transaction every plan of the shot is held FOR UPDATE, the one in use before is no longer selected, and lock_version of every plan of the shot rises by one
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     * @throws \RuntimeException code 409 when lock_version is not the one expected: nothing is written
     * @throws \InvalidArgumentException when is_selected, selected_at, lock_version, execution_json or execution_sha256 is given
     */
    public function select(string $id, int $expectedLockVersion, array $attributes = [], array $replacedAttributes = []): Video3DShotPlan;

    /**
     * @param  array<int, string>  $ids
     * @return int the plans among these ids that were proposed or approved and are now stale ("cần cập nhật"), each with lock_version raised by one; is_selected, approved_by and approved_at are kept
     */
    public function markStale(array $ids): int;

    /**
     * @param  Video3DShotPlan  $record  the plan the caller holds; it is written in place
     * @param  array<string, mixed>  $attributes  force filled, cast by the model; is_selected, selected_at and lock_version are refused, and so are execution_json and execution_sha256: the execution of a revision is written by createRevision() only, a change is a new revision
     * @return Video3DShotPlan the same instance, saved
     *
     * @throws \InvalidArgumentException
     */
    public function saveRecord(Video3DShotPlan $record, array $attributes): Video3DShotPlan;
}
