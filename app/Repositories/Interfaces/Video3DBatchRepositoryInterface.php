<?php

namespace App\Repositories\Interfaces;

use App\Models\Video3DBatch;
use Illuminate\Support\Collection;

/**
 * The runs of the whole 3D film of a project. A claim, a renewal, a release, a cancel request and a change of status are
 * each one conditional UPDATE (claim token, lease, lock_version, status), like the claim of a render: of two callers only
 * one is ever written, and none of them holds a row lock while it works.
 */
interface Video3DBatchRepositoryInterface extends RepositoryInterface
{
    /**
     * @param  array<string, mixed>  $attributes  force filled, cast by the model; project_id and operation_id required; status, when given, one of Video3DBatch::STATUSES (pending when not given), kind film when not given
     * @return Video3DBatch the batch of that project and operation read again from the table: the new one, or the one a call with the same operation already made (wasRecentlyCreated tells them apart; its own attributes are kept, the given ones are not written)
     *
     * @throws \InvalidArgumentException when project_id or operation_id is missing, the status is unknown, or lock_version, claim_token, lease_expires_at or cancel_requested_at is given: they are written by claim(), renew(), release(), requestCancel() and transition() only
     */
    public function create(array $attributes): Video3DBatch;

    /**
     * @param  string  $projectId
     * @param  ?string  $id  null still runs the lookup (id is null)
     * @return ?Video3DBatch the batch when it belongs to the project
     */
    public function findForProject(string $projectId, ?string $id): ?Video3DBatch;

    /**
     * @param  string  $projectId
     * @param  string  $operationId  the id of the click that started the batch
     * @return ?Video3DBatch the batch that operation started in the project
     */
    public function findByOperation(string $projectId, string $operationId): ?Video3DBatch;

    /**
     * @param  string  $projectId
     * @return ?Video3DBatch the newest batch of the project, of any status
     */
    public function latestOfProject(string $projectId): ?Video3DBatch;

    /**
     * @param  string  $projectId
     * @return ?Video3DBatch the newest batch of the project that has not ended (status not in Video3DBatch::TERMINAL): one being worked on, cancelled, or waiting for a person
     */
    public function activeOfProject(string $projectId): ?Video3DBatch;

    /**
     * @param  string  $id
     * @param  string  $token  the claim token of the worker, one per claim
     * @param  int  $leaseSeconds  how long the claim holds without a renewal, at least 1
     * @return bool whether the worker holds the batch now: it is in a status a worker takes (Video3DBatch::CLAIMABLE) and no lease of another token is running; a claim with the token that already holds it renews it. lock_version is not raised
     *
     * @throws \InvalidArgumentException when the token is empty or the lease is shorter than one second
     */
    public function claim(string $id, string $token, int $leaseSeconds): bool;

    /**
     * @param  string  $id
     * @param  string  $token
     * @param  int  $leaseSeconds  at least 1
     * @return bool whether the lease of that token was still running and now runs leaseSeconds from now; false once it ran out or another token holds the batch, and then the worker stops
     *
     * @throws \InvalidArgumentException when the token is empty or the lease is shorter than one second
     */
    public function renew(string $id, string $token, int $leaseSeconds): bool;

    /**
     * @param  string  $id
     * @param  string  $token
     * @return bool whether that token held the batch and holds it no more (claim token and lease cleared); false when another token holds it or none
     */
    public function release(string $id, string $token): bool;

    /**
     * @param  string  $id
     * @param  ?string  $token  the claim token of the worker that holds the batch; null for a person's action, which is written only while no worker holds a running lease
     * @param  int  $expectedLockVersion  lock_version of the batch as the caller read it
     * @param  list<string>  $from  the statuses the batch may be in
     * @param  string  $to  the status it moves to
     * @param  array<string, mixed>  $attributes  written with it, cast by the model: request_json, request_sha256, progress_json, result_json, error_json, started_at, finished_at. A status no worker takes (needs_review or one of Video3DBatch::TERMINAL) also clears the claim, so a person can act on it at once; a terminal one sets finished_at to now unless it is given. A worker writes its progress by a transition from its status to the same status
     * @return bool whether the batch moved: lock_version raised by one in the same UPDATE; false, writing nothing, when the lock_version, the status or the claim is not the one expected
     *
     * @throws \InvalidArgumentException when a status is unknown, or an attribute is not one of those above
     */
    public function transition(string $id, ?string $token, int $expectedLockVersion, array $from, string $to, array $attributes = []): bool;

    /**
     * @param  string  $id
     * @return bool whether a cancel is requested now: a batch that had not ended is cancelling, with cancel_requested_at now and lock_version raised by one, so no transition read before it is written; true again, writing nothing, for a batch already cancelling; false for a batch that ended or does not exist. The claim is kept: the worker that holds it stops what it started and moves it to cancelled. A worker goes by the status, never by cancel_requested_at alone
     */
    public function requestCancel(string $id): bool;

    /**
     * @param  int  $limit
     * @return Collection<int, Video3DBatch> the batches a worker may take now, oldest change first: in a status a worker takes (Video3DBatch::CLAIMABLE), with no claim or a lease that ran out
     */
    public function claimable(int $limit): Collection;
}
