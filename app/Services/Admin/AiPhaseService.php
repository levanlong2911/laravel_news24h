<?php

namespace App\Services\Admin;

use App\Models\AiPhase;
use App\Models\Category;
use App\Repositories\Interfaces\AiJsonSchemaRepositoryInterface;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\CategoryRepositoryInterface;
use App\Video\Superyacht\Spec\PhaseRevisions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The admin side of the prompts of the video phases.
 *
 * A revision is fixed once written: the model refuses any change and any delete, and a link belongs to the revision it
 * was written with. Saving is therefore always a new draft revision, and PhaseRevisions — the one place that numbers,
 * locks and publishes revisions — writes it. Nothing here publishes: a draft is never picked by a run, so saving one
 * changes no project.
 */
class AiPhaseService
{
    public function __construct(
        private AiPhaseRepositoryInterface $repository,
        private AiJsonSchemaRepositoryInterface $schemas,
        private CategoryRepositoryInterface $categories,
    ) {}

    public function getAll(array $filters = []): LengthAwarePaginator
    {
        return $this->repository->getAll($filters);
    }

    public function getById(string $id): ?AiPhase
    {
        return $this->repository->getById($id);
    }

    /** @return LengthAwarePaginator<AiPhase> the revisions of the phase of this one for its topic, newest first, without their text */
    public function history(AiPhase $phase): LengthAwarePaginator
    {
        return $this->repository->getHistory((string) $phase->category_id, (string) $phase->workflow_code, (string) $phase->phase_code);
    }

    /** @return Collection<int, Category> the topics whose category has a configured workflow; each carries it as workflow_code */
    public function topics(): Collection
    {
        return $this->categories->getAllCategories()
            ->filter(fn (Category $category): bool => $this->workflowOf($category->slug) !== null)
            ->each(fn (Category $category) => $category->setAttribute('workflow_code', $this->workflowOf($category->slug)))
            ->values();
    }

    /** @return Collection<int, \App\Models\AiJsonSchema> the published schemas a revision may link */
    public function publishedSchemas(): Collection
    {
        return $this->schemas->getPublished();
    }

    public function workflowOf(?string $slug): ?string
    {
        $workflow = config('video.superyacht.contracts.categories')[$slug ?? ''] ?? null;

        return is_string($workflow) && $workflow !== '' ? $workflow : null;
    }

    /**
     * The first draft of a phase the topic does not have yet. The workflow is the one the topic is configured with,
     * never one typed in.
     *
     * @param  array{category_id: string, phase_code: string, name: string, sort_order: int, prompt_content: string, change_note: string, links?: ?array}  $data
     *
     * @throws RuntimeException when the topic has no workflow or already has the phase
     */
    public function create(array $data, string $by): AiPhase
    {
        $category = $this->categories->findCategory($data['category_id']) ?? throw new RuntimeException('Không tìm thấy chủ đề.');
        $workflow = $this->workflowOf($category->slug) ?? throw new RuntimeException("Chủ đề {$category->slug} chưa cấu hình workflow.");

        // Told here in words; a save that writes the phase after this check is refused by createDraft under its lock.
        if ($this->repository->hasRevisions((string) $category->id, $workflow, $data['phase_code'])) {
            throw new RuntimeException("Chủ đề {$category->slug} đã có {$data['phase_code']} — mở một revision của nó và chọn \"Tạo revision\".");
        }

        try {
            return $this->revisions()->createDraft(
                (string) $category->id,
                $workflow,
                $data['phase_code'],
                $data['name'],
                (int) $data['sort_order'],
                self::normaliseText($data['prompt_content']),
                self::links($data['links'] ?? null) ?? [],
                $data['change_note'],
                $by,
                firstOnly: true,
            );
        } catch (QueryException $e) {
            // An import, which writes revisions under its own lock, numbered one at the same moment.
            throw CatalogWriteFailure::from($e, 'Tạo phase', "{$data['phase_code']} vừa được ghi revision ở một tiến trình khác — tải lại danh sách rồi mở revision đó. Không ghi gì.",
                ['phase_code' => $data['phase_code'], 'category' => $category->slug]);
        } catch (RuntimeException $e) {
            // PhaseRevisions refusals are short sentences without the text (a held lock, a link shape, an existing phase).
            Log::warning('[AiPhase] Tạo phase thất bại', ['phase_code' => $data['phase_code'], 'category' => $category->slug, 'exception' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * A new draft revision of the phase of $base, written from $base: its text and, when the form sends them, its links.
     *
     * @param  array{prompt_content: string, change_note: string, links?: ?array}  $data
     *
     * @throws RuntimeException when nothing changed, or PhaseRevisions refuses the revision
     */
    public function saveRevision(AiPhase $base, array $data, string $by): AiPhase
    {
        $content = self::normaliseText($data['prompt_content']);
        $links = array_key_exists('links', $data) ? (self::links($data['links']) ?? []) : null;

        if ($content === $base->prompt_content && ($links === null || self::sameLinks($links, self::linksOf($base)))) {
            throw new RuntimeException("Nội dung và liên kết giống hệt revision {$base->revision} — không tạo revision mới.");
        }

        try {
            return $this->revisions()->saveDraft($base, $content, $links, $data['change_note'], $by);
        } catch (QueryException $e) {
            throw CatalogWriteFailure::from($e, 'Lưu revision', "{$base->phase_code} vừa được ghi revision ở một tiến trình khác — tải lại rồi thử lại. Không ghi gì.",
                ['base_id' => (string) $base->id]);
        } catch (RuntimeException $e) {
            Log::warning('[AiPhase] Lưu revision thất bại', ['base_id' => (string) $base->id, 'exception' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * Line endings as LF, before any hash is taken. A textarea always posts CRLF, while every stored and seeded prompt
     * is LF: left as it is, a revision saved with no change of a word would carry another hash. The text of a revision
     * already written is never touched.
     */
    public static function normaliseText(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * @param  ?array<int, array<string, mixed>>  $rows  the links the form posted
     * @return ?list<array{role: string, slot_key: string, schema_id: string, data_pointer: string, validation_mode: string, is_required: bool}> in the shape PhaseRevisions writes; null for none posted
     */
    private static function links(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        return array_values(array_map(static fn (array $row): array => [
            'role' => (string) $row['role'],
            'slot_key' => (string) $row['slot_key'],
            'schema_id' => (string) $row['schema_id'],
            // An empty pointer (the whole answer) arrives as null: empty strings are turned into null for every request.
            'data_pointer' => (string) ($row['data_pointer'] ?? ''),
            'validation_mode' => (string) $row['validation_mode'],
            'is_required' => (bool) ($row['is_required'] ?? false),
        ], $rows));
    }

    /** @return list<array<string, mixed>> the links of a revision in the shape of links(), as getById loaded them */
    private static function linksOf(AiPhase $phase): array
    {
        return $phase->schemaLinks->map(static fn ($link): array => [
            'role' => (string) $link->role,
            'slot_key' => (string) $link->slot_key,
            'schema_id' => (string) $link->schema_id,
            'data_pointer' => (string) $link->data_pointer,
            'validation_mode' => (string) $link->validation_mode,
            'is_required' => (bool) $link->is_required,
        ])->all();
    }

    /** @param list<array<string, mixed>> $a @param list<array<string, mixed>> $b */
    private static function sameLinks(array $a, array $b): bool
    {
        $key = static fn (array $link): string => $link['role'].'/'.$link['slot_key'];
        $sorted = static function (array $links) use ($key): array {
            usort($links, static fn (array $x, array $y): int => strcmp($key($x), $key($y)));

            return $links;
        };

        return $sorted($a) === $sorted($b);
    }

    private function revisions(): PhaseRevisions
    {
        return PhaseRevisions::fromConfig((array) config('video.superyacht'));
    }
}
