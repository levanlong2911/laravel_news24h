<?php

namespace App\Services\Admin;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * A database refusal of a write of the prompt and schema catalogue, told in words.
 *
 * A QueryException carries the SQL and every bound value — the whole prompt or schema text — and, being a
 * RuntimeException, would reach the flash message, the session and the log as it is. Neither its message nor its
 * bindings go further than here: the screen gets a sentence, the log the SQLSTATE and the driver code with the ids the
 * caller gives.
 */
final class CatalogWriteFailure
{
    private const DUPLICATE = 1062;

    /** @var list<int> a lock wait, a deadlock, a row another write just linked or removed: the same write may pass when tried again */
    private const CONCURRENT = [1205, 1213, 1451, 1452];

    /**
     * @param  string  $action  what was written, for the log
     * @param  string  $duplicate  the sentence for a unique key another write took first
     * @param  array<string, scalar|null>  $context  ids and codes only, never the text
     */
    public static function from(QueryException $e, string $action, string $duplicate, array $context = []): RuntimeException
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        Log::warning("[AiCatalog] {$action} thất bại ở cơ sở dữ liệu", $context + ['sqlstate' => (string) $e->getCode(), 'driver_code' => $code]);

        return new RuntimeException(match (true) {
            $code === self::DUPLICATE => $duplicate,
            in_array($code, self::CONCURRENT, true) => 'Dữ liệu vừa được thay đổi cùng lúc — tải lại trang rồi thử lại. Không ghi gì.',
            default => 'Cơ sở dữ liệu từ chối lưu — không ghi gì; mã lỗi đã ghi vào log.',
        });
    }
}
