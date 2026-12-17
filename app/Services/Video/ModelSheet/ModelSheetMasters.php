<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Enums\DesignImageStatus;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Services\Video\DesignImageStore;
use App\Video\ModelSheet\ModelSheetMaster;
use App\Video\Moto\MotoContract;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The rendered master of a model-sheet set and its eight cells: what stops its approval (status, files, the cut, the
 * crops), the cut itself, and the master of a set found by id. The master image is never re-rendered here.
 */
final class ModelSheetMasters
{
    public function __construct(
        private readonly DesignImageStore $images,
        private readonly VideoDesignImageRepositoryInterface $designImages,
        private readonly VideoArtifactRepositoryInterface $artifacts,
    ) {}

    /** @return ModelSheetMaster the layout a master of the workflow is rendered and cut with */
    public static function master(?string $workflow): ModelSheetMaster
    {
        return MotoContract::is($workflow) ? new ModelSheetMaster((array) config('video.moto.model_sheet.master')) : ModelSheetMaster::fromConfig();
    }

    /** @return ?string the workflow of a model-sheet execution: moto for the moto execution, null for the superyacht one */
    private static function workflowOfExecution(string $execution): ?string
    {
        return $execution === ModelSheetService::execution(MotoContract::WORKFLOW) ? MotoContract::WORKFLOW : null;
    }

    /** @return ?VideoArtifact the file of a master: the first artifact rendered for it */
    public function fileOf(VideoDesignImage $image): ?VideoArtifact
    {
        return $this->artifacts->findFirstArtifactOfImage((string) $image->id);
    }

    /**
     * Lỗi chặn duyệt: thiếu ô, ô sai kích thước hoặc sai liên kết master, xử lý lỗi, file master/ô mất. `$deep` đọc lại
     * file và so sha256 (duyệt, xử lý lại, kiểm tra nguồn); panel chỉ kiểm file còn tồn tại.
     */
    public function blockingProblem(VideoDesignImage $image, VideoArtifact $artifact, bool $deep = false, ?array $crops = null): ?string
    {
        if (! in_array($image->status, [DesignImageStatus::RENDERED->value, DesignImageStatus::APPROVED->value], true)) {
            return 'Master ở trạng thái '.$image->status.' — không duyệt được.';
        }

        if (($problem = self::fileProblem((string) $artifact->storage_disk, (string) $artifact->storage_path, (string) $artifact->sha256, $deep)) !== null) {
            return 'File master '.$problem.' — cần render lại.';
        }

        $processing = (array) (($artifact->metadata_json ?? [])['model_sheet'] ?? []);

        if (($processing['ok'] ?? null) !== true) {
            return 'Master chưa được xử lý xong'.(is_string($processing['error'] ?? null) ? ' ('.$processing['error'].')' : '').' — bấm "Xử lý lại từ master".';
        }

        $master = self::master(self::workflowOfExecution((string) (($image->prompt_spec_json ?? [])['execution'] ?? '')));

        return $this->cropProblem($crops ?? $this->images->modelSheetCrops((string) $image->project_id, $artifact), $artifact, $deep, $master);
    }

    /**
     * Bộ ô hiện hành của master: đủ tám ô đúng thứ tự, đúng kích thước/tọa độ/hash master, file còn và (khi `$deep`)
     * đúng sha256.
     *
     * @param  list<array<string, mixed>>  $crops
     * @param  ModelSheetMaster  $master  the layout the master was rendered for
     */
    private function cropProblem(array $crops, VideoArtifact $artifact, bool $deep, ModelSheetMaster $master): ?string
    {
        $cells = $master->cells();

        if (array_column($crops, 'view_id') !== array_column($cells, 'id')) {
            return 'Master chưa có đủ '.count($cells).' ô theo đúng thứ tự — bấm "Xử lý lại từ master".';
        }

        foreach ($crops as $index => $crop) {
            $cell = $cells[$index];

            if ($crop['width'] !== $cell['width'] || $crop['height'] !== $cell['height'] || $crop['x'] !== $cell['x'] || $crop['y'] !== $cell['y']
                || $crop['master_sha256'] !== (string) $artifact->sha256) {
                return "Ô {$crop['view_id']} sai kích thước, tọa độ hoặc liên kết master.";
            }

            if (($problem = self::fileProblem($crop['disk'], $crop['path'], $crop['sha256'], $deep)) !== null) {
                return "File ô {$crop['view_id']} {$problem} — bấm \"Xử lý lại từ master\".";
            }
        }

        return null;
    }

    private static function fileProblem(string $disk, string $path, string $sha256, bool $deep): ?string
    {
        $filesystem = Storage::disk($disk);

        if ($path === '' || ! $filesystem->exists($path)) {
            return 'không còn trên đĩa';
        }

        if ($deep) {
            $bytes = $filesystem->get($path);

            if (! is_string($bytes) || ! hash_equals($sha256, hash('sha256', $bytes))) {
                return 'không khớp sha256';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $cell  a cell of DesignImageStore::modelSheetMastersFor(), its crops by artifact included
     * @param  ?VideoDesignImage  $image  the master the cell was built from, with its artifacts
     * @return array<string, ?string> artifact_id => lỗi chặn (null nếu duyệt được)
     */
    public function cellProblems(array $cell, ?VideoDesignImage $image): array
    {
        $problems = [];
        $artifacts = $image?->artifacts->keyBy(static fn (VideoArtifact $artifact): string => (string) $artifact->id);

        foreach ($cell['candidates'] as $candidate) {
            $artifact = $artifacts?->get((string) $candidate['id']);
            $problems[(string) $candidate['id']] = $image === null || $artifact === null
                ? 'Không đọc được master.'
                : $this->blockingProblem($image, $artifact, false, $cell['crops'][(string) $candidate['id']] ?? []);
        }

        return $problems;
    }

    /**
     * Kiểm file, cắt tám ô, đo cảnh báo, ghi ô và kết quả vào metadata master.
     *
     * @return array{0: bool, 1: string}
     */
    public function processArtifact(VideoPlanningStage $set, VideoDesignImage $image, ?VideoArtifact $artifact): array
    {
        if ($artifact === null) {
            return [false, 'Master không có file ảnh.'];
        }

        $master = self::master($set->input_json['workflow'] ?? null);
        $valid = fn (array $crops, VideoArtifact $current): bool => (($current->metadata_json ?? [])['model_sheet']['ok'] ?? null) === true
            && $this->cropProblem($crops, $current, true, $master) === null;
        $snapshot = (array) $set->output_json;
        $filesystem = Storage::disk((string) $artifact->storage_disk);

        try {
            // Master là nguồn của bộ ô: kiểm trước mọi đường ra, kể cả đường tắt bên dưới.
            $bytes = $filesystem->exists((string) $artifact->storage_path) ? $filesystem->get((string) $artifact->storage_path) : null;

            if (! is_string($bytes) || $bytes === '' || ! hash_equals((string) $artifact->sha256, hash('sha256', $bytes))) {
                throw new RuntimeException('File master không còn trên đĩa hoặc không khớp sha256 — không xử lý lại được, cần render lại.');
            }

            if (($snapshot['layout_sha256'] ?? null) !== $master->layoutSha256()) {
                throw new RuntimeException('Bố cục trong config đã đổi so với lúc mở bộ model sheet.');
            }
        } catch (RuntimeException $e) {
            $this->images->recordModelSheetProcessing($artifact, ['ok' => false, 'error' => $e->getMessage(), 'processed_at' => now()->toIso8601String()]);

            return [false, $e->getMessage()];
        }

        // Đường tắt: bộ ô đã đủ và đúng thì không cắt lại. Thiếu/hỏng thì cắt lại từ master đã lưu; kho kiểm lại trên
        // dòng master đã khoá trước khi ghi.
        if ($valid($this->images->modelSheetCrops((string) $image->project_id, $artifact), $artifact)) {
            return [true, 'already_processed'];
        }

        try {
            $decoded = $master->decode($bytes);
            $crops = $master->crop($decoded);
        } catch (RuntimeException $e) {
            $this->images->recordModelSheetProcessing($artifact, ['ok' => false, 'error' => $e->getMessage(), 'processed_at' => now()->toIso8601String()]);

            return [false, $e->getMessage()];
        }

        try {
            $stored = $this->images->storeModelSheetCrops((string) $image->project_id, $artifact, (string) $set->id, $crops, [
                'ok' => true,
                'processed_at' => now()->toIso8601String(),
                'master_sha256' => (string) $artifact->sha256,
                'layout_sha256' => (string) $snapshot['layout_sha256'],
            ], $valid);
        } catch (Throwable $e) {
            $this->images->recordModelSheetProcessing($artifact->refresh(), ['ok' => false, 'error' => 'Không lưu được ô cắt: '.$e->getMessage(), 'processed_at' => now()->toIso8601String()]);

            return [false, 'Không lưu được ô cắt: '.$e->getMessage()];
        }

        return [true, $stored];
    }

    public function masterOf(string $projectId, string $setId, string $imageId): ?VideoDesignImage
    {
        $image = $this->designImages->findForProjectOfType($projectId, DesignImageStore::MODEL_SHEET_MASTER_TYPE, $imageId);

        return $image !== null && (($image->prompt_spec_json ?? [])['model_sheet_set_id'] ?? null) === $setId ? $image : null;
    }
}
