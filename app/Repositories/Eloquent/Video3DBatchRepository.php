<?php

namespace App\Repositories\Eloquent;

use App\Models\Video3DBatch;
use App\Repositories\Interfaces\Video3DBatchRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class Video3DBatchRepository extends BaseRepository implements Video3DBatchRepositoryInterface
{
    /** @var list<string> the columns only claim(), renew(), release(), requestCancel() and transition() write */
    private const LEASE_COLUMNS = ['lock_version', 'claim_token', 'lease_expires_at', 'cancel_requested_at'];

    /** @var list<string> the columns a transition writes besides the status */
    private const TRANSITION_COLUMNS = ['request_json', 'request_sha256', 'progress_json', 'result_json', 'error_json', 'started_at', 'finished_at'];

    /** @var int the MySQL error of a second row under a unique key */
    private const DUPLICATE_KEY = 1062;

    public function getModel(): string
    {
        return Video3DBatch::class;
    }

    public function create(array $attributes): Video3DBatch
    {
        foreach (['project_id', 'operation_id'] as $column) {
            if (! isset($attributes[$column]) || (string) $attributes[$column] === '') {
                throw new InvalidArgumentException("A new batch needs {$column}.");
            }
        }

        $given = array_intersect(array_keys($attributes), self::LEASE_COLUMNS);

        if ($given !== []) {
            throw new InvalidArgumentException(implode(', ', $given).' is written by a claim, a cancel request or a transition only.');
        }

        if (array_key_exists('status', $attributes)) {
            self::refuseUnknown([$attributes['status']]);
        }

        try {
            return $this->model->getConnection()->transaction(function () use ($attributes): Video3DBatch {
                $record = $this->model->newInstance();
                $record->forceFill($attributes)->save();

                return $record->refresh();
            });
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== self::DUPLICATE_KEY) {
                throw $e;
            }

            return $this->ofOperation((string) $attributes['project_id'], (string) $attributes['operation_id'])->lockForUpdate()->first() ?? throw $e;
        }
    }

    public function findForProject(string $projectId, ?string $id): ?Video3DBatch
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->first();
    }

    public function findByOperation(string $projectId, string $operationId): ?Video3DBatch
    {
        return $this->ofOperation($projectId, $operationId)->first();
    }

    public function latestOfProject(string $projectId): ?Video3DBatch
    {
        return $this->model->newQuery()->where('project_id', $projectId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public function activeOfProject(string $projectId): ?Video3DBatch
    {
        return $this->model->newQuery()->where('project_id', $projectId)->whereNotIn('status', Video3DBatch::TERMINAL)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public function claim(string $id, string $token, int $leaseSeconds): bool
    {
        self::refuseLease($token, $leaseSeconds);
        $now = now();

        $written = $this->model->newQuery()->whereKey($id)
            ->whereIn('status', Video3DBatch::CLAIMABLE)
            ->where(fn (Builder $free) => $this->free($free, $now)->orWhere('claim_token', $token))
            ->update(['claim_token' => $token, 'lease_expires_at' => $now->copy()->addSeconds($leaseSeconds)]);

        return $written === 1 || $this->held($id, $token, $now)->whereIn('status', Video3DBatch::CLAIMABLE)->exists();
    }

    public function renew(string $id, string $token, int $leaseSeconds): bool
    {
        self::refuseLease($token, $leaseSeconds);
        $now = now();

        return $this->held($id, $token, $now)->update(['lease_expires_at' => $now->copy()->addSeconds($leaseSeconds)]) === 1
            || $this->held($id, $token, $now)->exists();
    }

    public function release(string $id, string $token): bool
    {
        if ($token === '') {
            return false;
        }

        return $this->model->newQuery()->whereKey($id)->where('claim_token', $token)->update(['claim_token' => null, 'lease_expires_at' => null]) === 1;
    }

    public function transition(string $id, ?string $token, int $expectedLockVersion, array $from, string $to, array $attributes = []): bool
    {
        self::refuseUnknown([...$from, $to]);
        $refused = array_diff(array_keys($attributes), self::TRANSITION_COLUMNS);

        if ($refused !== []) {
            throw new InvalidArgumentException(implode(', ', $refused).' is not written by a transition.');
        }

        $now = now();
        $values = ['status' => $to, 'lock_version' => $this->model->getConnection()->raw('lock_version + 1')];

        if (! in_array($to, Video3DBatch::CLAIMABLE, true)) {
            $values += ['claim_token' => null, 'lease_expires_at' => null];
        }

        if (in_array($to, Video3DBatch::TERMINAL, true) && ! array_key_exists('finished_at', $attributes)) {
            $attributes['finished_at'] = $now;
        }

        $query = $this->model->newQuery()->whereKey($id)->where('lock_version', $expectedLockVersion)->whereIn('status', array_values($from));
        $query = $token === null
            ? $query->where(fn (Builder $free) => $this->free($free, $now))
            : $query->where('claim_token', $token)->where('lease_expires_at', '>', $now);

        return $query->update($this->model->newInstance()->forceFill($attributes)->getAttributes() + $values) === 1;
    }

    public function requestCancel(string $id): bool
    {
        $written = $this->model->newQuery()->whereKey($id)
            ->whereNotIn('status', [...Video3DBatch::TERMINAL, Video3DBatch::STATUS_CANCELLING])
            ->update([
                'status' => Video3DBatch::STATUS_CANCELLING,
                'cancel_requested_at' => now(),
                'lock_version' => $this->model->getConnection()->raw('lock_version + 1'),
            ]);

        return $written === 1 || $this->model->newQuery()->whereKey($id)->where('status', Video3DBatch::STATUS_CANCELLING)->exists();
    }

    public function claimable(int $limit): Collection
    {
        $now = now();

        return $this->model->newQuery()
            ->whereIn('status', Video3DBatch::CLAIMABLE)
            ->where(fn (Builder $free) => $this->free($free, $now))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(max(0, $limit))
            ->get();
    }

    /** @return Builder the batch of that operation in the project */
    private function ofOperation(string $projectId, string $operationId): Builder
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('operation_id', $operationId);
    }

    /** @return Builder the batch while that token holds a lease that has not run out at $now */
    private function held(string $id, string $token, CarbonInterface $now): Builder
    {
        return $this->model->newQuery()->whereKey($id)->where('claim_token', $token)->where('lease_expires_at', '>', $now);
    }

    /** @return Builder the condition that no worker holds the batch at $now: no claim, or a lease that ran out */
    private function free(Builder $query, CarbonInterface $now): Builder
    {
        return $query->whereNull('claim_token')->orWhereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', $now);
    }

    /**
     * @param  list<mixed>  $statuses
     *
     * @throws InvalidArgumentException when one is not a status of a batch
     */
    private static function refuseUnknown(array $statuses): void
    {
        $unknown = array_diff(array_map('strval', $statuses), Video3DBatch::STATUSES);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown batch status: '.implode(', ', $unknown).'.');
        }
    }

    /** @throws InvalidArgumentException when the token is empty or the lease is shorter than one second */
    private static function refuseLease(string $token, int $leaseSeconds): void
    {
        if ($token === '' || $leaseSeconds < 1) {
            throw new InvalidArgumentException('A claim needs a token and a lease of at least one second.');
        }
    }
}
