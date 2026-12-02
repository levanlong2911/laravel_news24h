<?php

namespace App\Repositories\Interfaces;

use App\Models\AiJsonSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * store() / updateSchema() rather than create() / update(): BaseRepository already has those two names with other
 * signatures — update() returns bool — and the same names here would clash at class load.
 */
interface AiJsonSchemaRepositoryInterface extends RepositoryInterface
{
    /**
     * @param  array<int, string>  $schemaIds
     * @return Collection<int, \App\Models\AiJsonSchema> the schemas with these ids
     */
    public function findSchemasByIds(array $schemaIds): Collection;

    /**
     * @param  array{namespace?: ?string, status?: ?string, q?: ?string}  $filters
     * @return LengthAwarePaginator the schemas without their JSON, with how many phase revisions link each
     */
    public function getAll(array $filters = []): LengthAwarePaginator;

    /**
     * @return ?AiJsonSchema the schema with how many phase revisions link it (phase_links_count) and the newest
     *                       LINKS_SHOWN of those links, each with its revision (without its prompt text) and topic
     */
    public function getById(string $id): ?AiJsonSchema;

    /** @return Collection<int, AiJsonSchema> every published schema, for a phase revision to link */
    public function getPublished(): Collection;

    /**
     * The schema read under a row lock, for a change inside the caller's transaction.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findLockedOrFail(string $id): AiJsonSchema;

    public function store(array $data): AiJsonSchema;

    /** Writes $data on the schema as the caller read it (under its lock, in its transaction): no second read. */
    public function updateSchema(AiJsonSchema $schema, array $data): AiJsonSchema;

    /**
     * Deletes, in one transaction over rows it locked, the drafts no phase revision links and no kept schema refers
     * to. Each id is counted once: deleted, or kept as published (any status but draft), linked or referenced; an id
     * that is not there is missing.
     *
     * @param  array<int, string>  $ids
     * @return array{deleted: int, published: int, linked: int, referenced: int, missing: int}
     */
    public function deleteDraftsByIds(array $ids): array;
}
