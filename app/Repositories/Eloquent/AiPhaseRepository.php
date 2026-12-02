<?php

namespace App\Repositories\Eloquent;

use App\Enums\Paginate;
use App\Models\AiPhase;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AiPhaseRepository extends BaseRepository implements AiPhaseRepositoryInterface
{
    /** What a list of revisions shows: never the prompt text, which only the detail of one revision reads. */
    private const LIST_COLUMNS = [
        'id', 'category_id', 'workflow_code', 'phase_code', 'revision', 'kind', 'name', 'sort_order',
        'content_sha256', 'status', 'is_current', 'based_on_id', 'created_by', 'created_at', 'published_at',
    ];

    public function getModel(): string
    {
        return AiPhase::class;
    }

    public function getAll(array $filters = []): LengthAwarePaginator
    {
        // newQuery() for every call: the query BaseRepository builds once in its constructor would pile the filters up.
        $query = $this->model->newQuery()
            ->select(self::LIST_COLUMNS)
            ->with('category:id,name,slug')
            ->orderBy('category_id')
            ->orderBy('workflow_code')
            ->orderBy('sort_order')
            ->orderBy('phase_code')
            ->orderByDesc('revision');

        foreach (['category_id', 'phase_code', 'status'] as $column) {
            if (($filters[$column] ?? null) !== null && $filters[$column] !== '') {
                $query->where($column, $filters[$column]);
            }
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            $like = '%'.AiJsonSchemaRepository::literalLike((string) $filters['q']).'%';
            $query->where(static fn ($q) => $q->where('name', 'like', $like)->orWhere('phase_code', 'like', $like));
        }

        return $query->paginate(Paginate::PAGE->value)->withQueryString();
    }

    public function getById(string $id): ?AiPhase
    {
        return $this->model->newQuery()
            ->with(['category:id,name,slug', 'schemaLinks.schema:id,namespace,schema_key,version,name,status'])
            ->find($id);
    }

    public function getHistory(string $categoryId, string $workflow, string $phaseCode): LengthAwarePaginator
    {
        return $this->model->newQuery()
            ->select([...self::LIST_COLUMNS, 'change_note'])
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->orderByDesc('revision')
            ->paginate(Paginate::PAGE->value, ['*'], 'history_page');
    }

    public function hasRevisions(string $categoryId, string $workflow, string $phaseCode): bool
    {
        return $this->model->newQuery()
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->exists();
    }

    public function findPhase(?string $phaseId): ?AiPhase
    {
        return $this->model->newQuery()->find($phaseId);
    }

    public function findPhaseOrFail(?string $phaseId): AiPhase
    {
        return $this->model->newQuery()->findOrFail($phaseId);
    }

    public function findPhasesByIds(array $phaseIds): Collection
    {
        return $this->model->newQuery()->whereIn('id', $phaseIds)->get();
    }

    public function findRevisionsOfPhase(string $categoryId, string $workflow, string $phaseCode): array
    {
        return $this->model->newQuery()
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->get()
            ->all();
    }

    public function findCurrentRevisions(string $categoryId, string $workflow, string $phaseCode): Collection
    {
        return $this->model->newQuery()
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->where('is_current', true)
            ->get();
    }

    public function findSchemaLinksWithSchemas(AiPhase $phase): Collection
    {
        return $phase->schemaLinks()->with('schema')->get();
    }
}
