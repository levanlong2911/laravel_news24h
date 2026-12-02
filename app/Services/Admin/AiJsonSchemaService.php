<?php

namespace App\Services\Admin;

use App\Models\AiJsonSchema;
use App\Repositories\Interfaces\AiJsonSchemaRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The admin side of the JSON schemas of the video phases.
 *
 * A draft may be edited and deleted; a published schema is fixed — the model refuses any change and any delete — and
 * is changed only by adding a new version. Nothing here publishes: publishing waits for the schema checks shared with
 * the release command.
 */
class AiJsonSchemaService
{
    public function __construct(
        private AiJsonSchemaRepositoryInterface $repository,
    ) {}

    public function getAll(array $filters = []): LengthAwarePaginator
    {
        return $this->repository->getAll($filters);
    }

    public function getById(string $id): ?AiJsonSchema
    {
        return $this->repository->getById($id);
    }

    /**
     * @param  array{namespace: string, schema_key: string, version: string, name: string, schema_content: string, change_note: string}  $data
     *
     * @throws RuntimeException in words when the database refuses the insert (a version another save took first)
     */
    public function createDraft(array $data, string $by): AiJsonSchema
    {
        try {
            return $this->repository->store([
                ...self::content($data),
                'dependencies' => [],
                'status' => AiJsonSchema::DRAFT,
                'created_by' => $by,
            ]);
        } catch (QueryException $e) {
            throw CatalogWriteFailure::from($e, 'Tạo schema nháp', self::taken($data), self::label($data));
        }
    }

    /**
     * @param  array{namespace: string, schema_key: string, version: string, name: string, schema_content: string, change_note: string, expected_stamp: string}  $data
     *
     * @throws RuntimeException when the schema is published, any of its fields was saved since the form was opened, or
     *                          the database refuses the update
     */
    public function updateDraft(string $id, array $data): AiJsonSchema
    {
        try {
            return DB::transaction(function () use ($id, $data): AiJsonSchema {
                $schema = $this->repository->findLockedOrFail($id);

                if ($schema->status !== AiJsonSchema::DRAFT) {
                    throw new RuntimeException("Schema {$schema->namespace}/{$schema->schema_key}@{$schema->version} đã phát hành — không sửa; tạo version mới từ nó.");
                }

                if (! hash_equals($schema->draftStamp(), (string) $data['expected_stamp'])) {
                    throw new RuntimeException('Bản nháp vừa được người khác lưu sau khi bạn mở trang — tải lại trang rồi sửa lại. Không ghi gì.');
                }

                return $this->repository->updateSchema($schema, self::content($data));
            });
        } catch (QueryException $e) {
            throw CatalogWriteFailure::from($e, 'Sửa schema nháp', self::taken($data), ['id' => $id] + self::label($data));
        }
    }

    /**
     * @param  array<int, string>  $ids
     * @return array{deleted: int, published: int, linked: int, referenced: int, missing: int}
     *
     * @throws RuntimeException in words when the database refuses the delete (a link written to a draft meanwhile);
     *                          the transaction is rolled back, so nothing is deleted
     */
    public function deleteDraftsByIds(array $ids): array
    {
        try {
            $result = $this->repository->deleteDraftsByIds($ids);
        } catch (QueryException $e) {
            throw CatalogWriteFailure::from($e, 'Xoá schema nháp', 'Một schema vừa được ghi cùng lúc — tải lại trang rồi thử lại. Không ghi gì.', ['count' => count($ids)]);
        }

        if ($result['published'] + $result['linked'] + $result['referenced'] > 0) {
            Log::info('[AiJsonSchema] Giữ lại schema đã phát hành, đang được prompt liên kết hoặc schema khác tham chiếu', ['ids' => $ids] + $result);
        }

        return $result;
    }

    /** @param array<string, mixed> $data */
    private static function taken(array $data): string
    {
        return "{$data['namespace']}/{$data['schema_key']}@{$data['version']} vừa được tạo hoặc đổi sang ở một lần lưu khác — chọn version khác. Không ghi gì.";
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{namespace: string, schema_key: string, version: string}
     */
    private static function label(array $data): array
    {
        return ['namespace' => (string) $data['namespace'], 'schema_key' => (string) $data['schema_key'], 'version' => (string) $data['version']];
    }

    /**
     * The stored fields of a draft from what the form posted. Line endings become LF before the hash is taken, as for a
     * prompt; the $id and $schema the document declares are recorded as they are.
     *
     * @return array<string, mixed>
     */
    private static function content(array $data): array
    {
        $content = AiPhaseService::normaliseText((string) $data['schema_content']);
        $decoded = json_decode($content);

        return [
            'namespace' => $data['namespace'],
            'schema_key' => $data['schema_key'],
            'version' => $data['version'],
            'name' => $data['name'],
            'schema_content' => $content,
            'schema_sha256' => hash('sha256', $content),
            'json_schema_id' => is_object($decoded) && is_string($decoded->{'$id'} ?? null) ? $decoded->{'$id'} : null,
            'json_schema_dialect' => is_object($decoded) && is_string($decoded->{'$schema'} ?? null) ? $decoded->{'$schema'} : null,
            'change_note' => $data['change_note'],
        ];
    }
}
