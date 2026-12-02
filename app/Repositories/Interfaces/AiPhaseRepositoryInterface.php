<?php

namespace App\Repositories\Interfaces;

use App\Models\AiPhase;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AiPhaseRepositoryInterface extends RepositoryInterface
{
    /**
     * @param  array{category_id?: ?string, phase_code?: ?string, status?: ?string, q?: ?string}  $filters
     * @return LengthAwarePaginator the revisions of every topic, newest revision of a phase first, with their category;
     *                              without their prompt text and change note
     */
    public function getAll(array $filters = []): LengthAwarePaginator;

    /** @return ?AiPhase the revision with its category and its schema links, each with its schema (without its text) */
    public function getById(string $id): ?AiPhase;

    /** @return LengthAwarePaginator the revisions of the phase, newest first, without their prompt text (page `history_page`) */
    public function getHistory(string $categoryId, string $workflow, string $phaseCode): LengthAwarePaginator;

    /** Whether the category has any revision of the phase, whatever its status. */
    public function hasRevisions(string $categoryId, string $workflow, string $phaseCode): bool;

    /**
     * @param  ?string  $phaseId  null still runs the lookup (id is null)
     * @return ?AiPhase the phase revision
     */
    public function findPhase(?string $phaseId): ?AiPhase;

    /**
     * @param  ?string  $phaseId
     * @return AiPhase the phase revision
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findPhaseOrFail(?string $phaseId): AiPhase;

    /**
     * @param  array<int, string>  $phaseIds
     * @return Collection<int, AiPhase> the phase revisions with these ids
     */
    public function findPhasesByIds(array $phaseIds): Collection;

    /**
     * @param  string  $categoryId
     * @param  string  $workflow
     * @param  string  $phaseCode
     * @return list<AiPhase> every revision of the phase of the workflow for the category, whatever its status
     */
    public function findRevisionsOfPhase(string $categoryId, string $workflow, string $phaseCode): array;

    /**
     * @param  string  $categoryId
     * @param  string  $workflow
     * @param  string  $phaseCode
     * @return Collection<int, AiPhase> the revisions of the phase of the workflow for the category marked current
     */
    public function findCurrentRevisions(string $categoryId, string $workflow, string $phaseCode): Collection;

    /**
     * @param  AiPhase  $phase
     * @return Collection<int, \App\Models\AiPhaseSchema> the schema links of the revision with their schema eager loaded, in no given order
     */
    public function findSchemaLinksWithSchemas(AiPhase $phase): Collection;
}
