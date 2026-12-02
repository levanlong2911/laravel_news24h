<?php

namespace App\Repositories\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Revisions of a record of a project of which one row per scope is the one in use (is_selected): the 3D model of a project,
 * the 3D plan of a shot. A revision number is taken while the project row is held, so two callers never get the same one;
 * the row in use changes only through selectIn(), which holds every row of the scope, refuses a lock_version the page did
 * not see, and raises lock_version of every row of the scope, so a page drawn before any selection of the scope is refused.
 *
 * @property Model $model
 */
trait SelectableRevisionRepository
{
    /**
     * @param  string  $projectId
     * @param  array<string, mixed>  $scope  column => value of the rows that number their revisions together, project_id included
     * @return int the revision a new row of the scope takes; the project row is held FOR UPDATE, so call inside the caller's transaction
     *
     * @throws ModelNotFoundException when the project does not exist
     */
    protected function nextRevisionIn(string $projectId, array $scope): int
    {
        $this->model->project()->getRelated()->newQuery()->whereKey($projectId)->lockForUpdate()->firstOrFail();

        return 1 + (int) $this->model->newQuery()->where($scope)->max('revision');
    }

    /**
     * @param  list<string>  $scopeColumns  the columns of the scope, project_id first
     * @param  array<string, mixed>  $attributes  force filled; revision is the next of the scope whatever is given
     * @return Model the new row read again from the table, not in use
     *
     * @throws InvalidArgumentException when a column of the scope is missing or a selection column is given
     */
    protected function createRevisionIn(array $scopeColumns, array $attributes): Model
    {
        $this->refuseSelectionColumns($attributes);

        foreach ($scopeColumns as $column) {
            if (! isset($attributes[$column]) || (string) $attributes[$column] === '') {
                throw new InvalidArgumentException("A new revision needs {$column}.");
            }
        }

        return $this->model->getConnection()->transaction(function () use ($scopeColumns, $attributes): Model {
            $scope = array_intersect_key($attributes, array_flip($scopeColumns));
            $record = $this->model->newInstance();
            $record->forceFill(array_replace($attributes, ['revision' => $this->nextRevisionIn((string) $attributes['project_id'], $scope)]))->save();

            return $record->refresh();
        });
    }

    /**
     * @param  list<string>  $scopeColumns  the columns of the scope, project_id first
     * @param  string  $id
     * @param  int  $expectedLockVersion  lock_version of the row as the page showed it
     * @param  array<string, mixed>  $attributes  written on the row as it becomes the one in use (e.g. status, approved_by, approved_at)
     * @param  array<string, mixed>  $replacedAttributes  written on the row it replaces, if any (e.g. status superseded)
     * @return Model the row in use, as written
     *
     * @throws ModelNotFoundException when the row does not exist
     * @throws RuntimeException code 409 when lock_version of the row is not the one expected
     * @throws InvalidArgumentException when a selection column is given
     */
    protected function selectIn(array $scopeColumns, string $id, int $expectedLockVersion, array $attributes, array $replacedAttributes): Model
    {
        $this->refuseSelectionColumns($attributes);
        $this->refuseSelectionColumns($replacedAttributes);

        return $this->model->getConnection()->transaction(function () use ($scopeColumns, $id, $expectedLockVersion, $attributes, $replacedAttributes): Model {
            $found = $this->model->newQuery()->whereKey($id)->first($scopeColumns)
                ?? throw (new ModelNotFoundException)->setModel($this->model::class, [$id]);
            $rows = $this->model->newQuery()->where($found->only($scopeColumns))->orderBy('revision')->lockForUpdate()->get();
            $target = $rows->first(static fn (Model $row): bool => (string) $row->getKey() === $id)
                ?? throw (new ModelNotFoundException)->setModel($this->model::class, [$id]);

            if ((int) $target->lock_version !== $expectedLockVersion) {
                throw new RuntimeException('Phiên bản này đã thay đổi ở thao tác khác. Tải lại trang trước khi chọn.', 409);
            }

            $replaced = $rows->filter(static fn (Model $row): bool => (bool) $row->is_selected && ! $row->is($target));

            foreach ($replaced as $row) {
                $row->forceFill(array_replace($replacedAttributes, ['is_selected' => false, 'lock_version' => (int) $row->lock_version + 1]))->save();
            }

            $others = $rows->reject(static fn (Model $row): bool => $row->is($target) || $replaced->contains($row))->modelKeys();

            if ($others !== []) {
                $this->model->newQuery()->whereKey($others)->toBase()->increment('lock_version');
            }

            $target->forceFill(array_replace($attributes, ['is_selected' => true, 'selected_at' => now(), 'lock_version' => (int) $target->lock_version + 1]))->save();

            return $target;
        });
    }

    /**
     * @param  array<int, string>  $ids
     * @param  list<string>  $staleable  the statuses that become stale
     * @param  string  $stale  the stale status
     * @return int the rows among these ids in one of those statuses now stale, each with lock_version raised by one
     */
    protected function markStaleRows(array $ids, array $staleable, string $stale): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->model->newQuery()
            ->whereKey(array_values($ids))
            ->whereIn('status', $staleable)
            ->update(['status' => $stale, 'lock_version' => $this->model->getConnection()->raw('lock_version + 1')]);
    }

    /**
     * @param  Model  $record
     * @param  array<string, mixed>  $attributes  force filled, cast by the model
     * @return Model the same instance, saved
     *
     * @throws InvalidArgumentException when a selection column is given
     */
    protected function saveRevisionRecord(Model $record, array $attributes): Model
    {
        $this->refuseSelectionColumns($attributes);
        $record->forceFill($attributes)->save();

        return $record;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return void
     *
     * @throws InvalidArgumentException when is_selected, selected_at or lock_version is given: they are written by selectIn() and markStaleRows() only
     */
    private function refuseSelectionColumns(array $attributes): void
    {
        $given = array_intersect(array_keys($attributes), ['is_selected', 'selected_at', 'lock_version']);

        if ($given !== []) {
            throw new InvalidArgumentException(implode(', ', $given).' is written by a selection only.');
        }
    }
}
