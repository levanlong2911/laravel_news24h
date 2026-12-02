<?php

namespace App\Repositories\Eloquent;

use App\Enums\Paginate;
use App\Models\AiJsonSchema;
use App\Models\AiPhaseSchema;
use App\Repositories\Interfaces\AiJsonSchemaRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AiJsonSchemaRepository extends BaseRepository implements AiJsonSchemaRepositoryInterface
{
    /** What a list of schemas shows: never the JSON, which only the detail of one schema reads. */
    private const LIST_COLUMNS = [
        'id', 'namespace', 'schema_key', 'version', 'name', 'schema_sha256', 'json_schema_id', 'status',
        'created_by', 'created_at', 'published_at',
    ];

    /** How many of the phase revisions linking a schema its detail lists, newest link first; the count is of all. */
    public const LINKS_SHOWN = 50;

    public function getModel(): string
    {
        return AiJsonSchema::class;
    }

    public function findSchemasByIds(array $schemaIds): Collection
    {
        return $this->model->newQuery()->whereIn('id', $schemaIds)->get();
    }

    public function getAll(array $filters = []): LengthAwarePaginator
    {
        // newQuery() for every call: the query BaseRepository builds once in its constructor would pile the filters up.
        $query = $this->model->newQuery()
            ->select(self::LIST_COLUMNS)
            ->withCount('phaseLinks')
            ->orderBy('namespace')
            ->orderBy('schema_key')
            ->orderByDesc('created_at')
            // Versions written in the same second (an import) tie on created_at; the id keeps every page in one order.
            ->orderBy('id');

        foreach (['namespace', 'status'] as $column) {
            if (($filters[$column] ?? null) !== null && $filters[$column] !== '') {
                $query->where($column, $filters[$column]);
            }
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            $like = '%'.self::literalLike((string) $filters['q']).'%';
            $query->where(static fn ($q) => $q->where('schema_key', 'like', $like)->orWhere('name', 'like', $like));
        }

        return $query->paginate(Paginate::PAGE->value)->withQueryString();
    }

    public function getById(string $id): ?AiJsonSchema
    {
        return $this->model->newQuery()
            ->withCount('phaseLinks')
            ->with(['phaseLinks' => static fn ($links) => $links
                ->latest('created_at')
                ->orderByDesc('id')
                ->limit(self::LINKS_SHOWN)
                ->with(['phase:id,category_id,workflow_code,phase_code,revision,name,status,is_current', 'phase.category:id,name,slug']),
            ])
            ->find($id);
    }

    public function getPublished(): Collection
    {
        return $this->model->newQuery()
            ->where('status', AiJsonSchema::PUBLISHED)
            ->orderBy('namespace')
            ->orderBy('schema_key')
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->get(['id', 'namespace', 'schema_key', 'version', 'name']);
    }

    /** The search text as LIKE reads it literally: \ % and _ are escaped with the default escape character. */
    public static function literalLike(string $text): string
    {
        return addcslashes($text, '\\%_');
    }

    public function findLockedOrFail(string $id): AiJsonSchema
    {
        return $this->model->newQuery()->lockForUpdate()->findOrFail($id);
    }

    public function store(array $data): AiJsonSchema
    {
        return $this->model->newQuery()->create($data);
    }

    public function updateSchema(AiJsonSchema $schema, array $data): AiJsonSchema
    {
        // The model refuses any change to a published schema.
        $schema->update($data);

        return $schema;
    }

    public function deleteDraftsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return DB::transaction(function () use ($ids): array {
            // Read under a row lock: a change of one of these rows, and a link written to one (its foreign key checks
            // the row), waits for this transaction, so what is decided below is what the rows are when they go.
            $rows = $this->model->newQuery()->whereIn('id', $ids)->lockForUpdate()->get(['id', 'status']);
            $result = ['deleted' => 0, 'published' => 0, 'linked' => 0, 'referenced' => 0, 'missing' => count($ids) - $rows->count()];
            $drafts = [];

            foreach ($rows as $row) {
                if ($row->status === AiJsonSchema::DRAFT) {
                    $drafts[(string) $row->id] = true;
                } else {
                    $result['published']++;
                }
            }

            if ($drafts === []) {
                return $result;
            }

            foreach (AiPhaseSchema::query()->whereIn('schema_id', array_keys($drafts))->distinct()->pluck('schema_id') as $linked) {
                unset($drafts[(string) $linked]);
                $result['linked']++;
            }

            // A draft another schema refers to ($ref; the import stores them as {uri: id}) stays while that schema stays:
            // one that goes in this same delete does not keep it, one that is kept does — round after round.
            $referrers = $drafts === [] ? collect() : $this->model->newQuery()
                ->where(static function ($query) use ($drafts): void {
                    foreach (array_keys($drafts) as $id) {
                        $query->orWhereRaw("JSON_SEARCH(dependencies, 'one', ?) IS NOT NULL", [$id]);
                    }
                })
                ->get(['id', 'dependencies']);

            do {
                $kept = false;

                foreach ($referrers as $referrer) {
                    if (isset($drafts[(string) $referrer->id])) {
                        continue;
                    }

                    foreach ((array) $referrer->dependencies as $target) {
                        if (isset($drafts[$target])) {
                            unset($drafts[$target]);
                            $result['referenced']++;
                            $kept = true;
                        }
                    }
                }
            } while ($kept);

            // Still only a draft goes: the statement that deletes checks the status the decision was made on.
            $result['deleted'] = $drafts === [] ? 0 : $this->model->newQuery()
                ->whereIn('id', array_keys($drafts))
                ->where('status', AiJsonSchema::DRAFT)
                ->delete();
            $result['published'] += count($drafts) - $result['deleted'];

            return $result;
        });
    }
}
