<?php

namespace App\Repositories\Eloquent;

use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class VideoArtifactRepository extends BaseRepository implements VideoArtifactRepositoryInterface
{
    private const SHEET_COLUMNS = ['id', 'project_id', 'design_image_id', 'role', 'storage_disk', 'storage_path', 'sha256', 'width', 'height', 'metadata_json', 'created_at'];

    public function getModel(): string
    {
        return VideoArtifact::class;
    }

    public function findArtifactOrFail(?string $artifactId): VideoArtifact
    {
        return $this->model->newQuery()->whereKey($artifactId)->firstOrFail();
    }

    public function findOwnedArtifact(string $projectId, ?string $artifactId): ?VideoArtifact
    {
        return $this->model->newQuery()->where('project_id', $projectId)->find($artifactId);
    }

    public function findKeyframeArtifact(string $projectId, string $artifactId, string $designImageId): ?VideoArtifact
    {
        return $this->model->newQuery()->whereKey($artifactId)->where('project_id', $projectId)->where('design_image_id', $designImageId)->first();
    }

    public function findFirstArtifactOfImage(string $designImageId): ?VideoArtifact
    {
        return $this->model->newQuery()->where('design_image_id', $designImageId)->orderBy('created_at')->orderBy('id')->first();
    }

    public function findArtifactOfImage(?string $artifactId, string $designImageId): ?VideoArtifact
    {
        return $this->model->newQuery()
            ->whereKey($artifactId)
            ->where('design_image_id', $designImageId)
            ->first();
    }

    public function findOwnedArtifactsByIds(string $projectId, array|Collection $artifactIds): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->whereIn('id', $artifactIds)->get();
    }

    public function findOwnedArtifactsWithRoleByIds(string $projectId, string $role, array|Collection $artifactIds): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('role', $role)->whereIn('id', $artifactIds)->get();
    }

    public function findCameraGuide(string $projectId, string $role, array $binding): ?VideoArtifact
    {
        $query = $this->model->newQuery()->where('project_id', $projectId)->where('artifact_type', 'image')->where('role', $role);

        foreach ($binding as $field => $value) {
            $query->where('metadata_json->'.$field, $value);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public function findArtifactsByIds(array|Collection $artifactIds): Collection
    {
        return $this->model->newQuery()->whereIn('id', $artifactIds)->get();
    }

    public function findArtifactSizesByIds(array|Collection $artifactIds): Collection
    {
        return $this->model->newQuery()->whereIn('id', $artifactIds)->get(['id', 'width', 'height']);
    }

    public function pluckOwnedShaByIds(string $projectId, array|Collection $artifactIds): array
    {
        return array_map('strval', $this->model->newQuery()->where('project_id', $projectId)->whereIn('id', $artifactIds)->pluck('sha256', 'id')->all());
    }

    public function pluckShaByIds(array|Collection $artifactIds): array
    {
        return array_map('strval', $this->model->newQuery()->whereIn('id', $artifactIds)->pluck('sha256', 'id')->all());
    }

    public function findSheetCrops(string $projectId, string $masterArtifactId, string $role): Collection
    {
        return $this->findSheetCropsByMasterIds($projectId, [$masterArtifactId], $role);
    }

    public function findArtifactsByImageIds(string $projectId, array $imageIds): Collection
    {
        if ($imageIds === []) {
            return collect();
        }

        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->whereIn('design_image_id', array_values($imageIds))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(self::SHEET_COLUMNS);
    }

    public function changeSignatureOfImageType(string $projectId, string $imageType, string $role): string
    {
        $rows = $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where(static fn (Builder $query) => $query
                ->where('role', $role)
                ->orWhereIn('design_image_id', VideoDesignImage::query()->select('id')->where('project_id', $projectId)->where('image_type', $imageType)))
            ->orderBy('id')
            ->selectRaw('id, design_image_id, role, storage_disk, storage_path, sha256, md5(metadata_json) as metadata')
            ->toBase()
            ->get();

        return $rows->count().'@'.md5((string) json_encode($rows->map(static fn (object $row): array => (array) $row)->all()));
    }

    public function findSheetCropsByMasterIds(string $projectId, array $masterArtifactIds, string $role): Collection
    {
        if ($masterArtifactIds === []) {
            return collect();
        }

        $ids = array_values($masterArtifactIds);

        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('role', $role)
            ->whereNull('design_image_id')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.master_artifact_id')) IN (".implode(', ', array_fill(0, count($ids), '?')).')', $ids)
            ->whereRaw("JSON_EXTRACT(metadata_json, '$.superseded_at') IS NULL")
            ->get(self::SHEET_COLUMNS);
    }
}
