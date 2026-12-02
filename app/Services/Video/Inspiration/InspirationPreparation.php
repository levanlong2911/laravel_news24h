<?php

declare(strict_types=1);

namespace App\Services\Video\Inspiration;

/**
 * Bước chuẩn bị của MỘT lượt Phase 1, gắn với dự án của lượt đó.
 *
 * StageQueue gọi bước chuẩn bị không kèm tham số và chỉ gọi khi cần: sau khi kiểm chống gửi trùng, trong khối bắt
 * lỗi của nó (submit), và lần nữa khi worker nhận lượt để so nguồn (execute). Đối tượng này giữ project id cho đúng
 * lượt đó, nên prepare() là một hàm có tên thay vì một closure. Tạo mới cho từng lượt — không giữ trong service dùng chung.
 */
final class InspirationPreparation
{
    public function __construct(
        private readonly string $projectId,
        private readonly InspirationInputBuilder $inputBuilder,
    ) {}

    /** @return array<string, mixed> the run StageQueue sends, as InspirationInputBuilder::build() makes it */
    public function prepare(): array
    {
        return $this->inputBuilder->build($this->projectId);
    }
}
