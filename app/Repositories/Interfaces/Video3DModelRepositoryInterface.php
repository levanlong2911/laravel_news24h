<?php

namespace App\Repositories\Interfaces;

use App\Models\Video3DModel;
use Illuminate\Support\Collection;

interface Video3DModelRepositoryInterface extends RepositoryInterface
{
    /** Call under the project lock: only reusable successful procedural revisions of these exact inputs. */
    public function proceduralBuild(string $projectId, string $buildKey): ?Video3DModel;

    /** A retry is tied to its original inputs, including after a source/template change. */
    public function proceduralOperation(string $projectId, string $operationId): ?Video3DModel;

    /**
     * @param  string  $id
     * @return Video3DModel the revision, of any project
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findOrFail(string $id): Video3DModel;

    /**
     * @param  string  $projectId
     * @param  ?string  $id  null still runs the lookup (id is null)
     * @return ?Video3DModel the revision when it belongs to the project
     */
    public function findForProject(string $projectId, ?string $id): ?Video3DModel;

    /**
     * @param  string  $projectId
     * @param  ?string  $id
     * @return Video3DModel the revision when it belongs to the project
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findForProjectOrFail(string $projectId, ?string $id): Video3DModel;

    /**
     * @param  string  $id
     * @return ?Video3DModel the revision locked FOR UPDATE; call inside the caller's transaction
     */
    public function lockRecord(string $id): ?Video3DModel;

    /**
     * @param  string  $projectId
     * @return int the revision number a new 3D model of the project takes; the project row is held FOR UPDATE, so call inside the caller's transaction
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the project does not exist
     */
    public function nextRevision(string $projectId): int;

    /**
     * @param  array<string, mixed>  $attributes  force filled, project_id required; revision is the next of the project whatever is given; is_selected, selected_at and lock_version are refused
     * @return Video3DModel the new revision read again from the table, not in use, made in its own transaction (a savepoint inside the caller's)
     *
     * @throws \InvalidArgumentException
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the project does not exist
     */
    public function createRevision(array $attributes): Video3DModel;

    /**
     * @param  string  $projectId
     * @return ?Video3DModel the newest revision of the project, of any status
     */
    public function latestOfProject(string $projectId): ?Video3DModel;

    /**
     * @param  string  $projectId
     * @return ?Video3DModel the revision of the project in use (is_selected), whatever its status — a stale one included
     */
    public function selectedOfProject(string $projectId): ?Video3DModel;

    /**
     * @param  string  $projectId
     * @param  list<string>  $columns
     * @return Collection<int, Video3DModel> every revision of the project, newest first
     */
    public function revisionsOfProject(string $projectId, array $columns = ['*']): Collection;

    /**
     * @param  string  $id
     * @param  int  $expectedLockVersion  lock_version of the revision as the page showed it
     * @param  array<string, mixed>  $attributes  written on the revision as it comes into use (e.g. status approved, approved_by, approved_at)
     * @param  array<string, mixed>  $replacedAttributes  written on the revision it replaces, if any (e.g. status superseded)
     * @return Video3DModel the revision now in use. In one transaction every revision of the project is held FOR UPDATE, the one in use before is no longer selected, and lock_version of every revision of the project rises by one
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     * @throws \RuntimeException code 409 when lock_version is not the one expected: nothing is written
     * @throws \InvalidArgumentException when is_selected, selected_at or lock_version is given
     */
    public function select(string $id, int $expectedLockVersion, array $attributes = [], array $replacedAttributes = []): Video3DModel;

    /**
     * @param  array<int, string>  $ids
     * @return int the revisions among these ids that were proposed or approved and are now stale ("cần cập nhật"), each with lock_version raised by one; is_selected, approved_by and approved_at are kept
     */
    public function markStale(array $ids): int;

    /**
     * @param  Video3DModel  $record  the revision the caller holds; it is written in place
     * @param  array<string, mixed>  $attributes  force filled, cast by the model; is_selected, selected_at and lock_version are refused
     * @return Video3DModel the same instance, saved
     *
     * @throws \InvalidArgumentException
     */
    public function saveRecord(Video3DModel $record, array $attributes): Video3DModel;
}
