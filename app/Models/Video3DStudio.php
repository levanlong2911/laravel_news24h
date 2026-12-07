<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A build of the 3D animation studio of a project: its draft and the version every save must name (Video3DStudioService). */
class Video3DStudio extends Model
{
    use HasUuids;

    protected $table = 'video_3d_studios';

    protected $fillable = ['project_id', 'title', 'draft_json', 'draft_version', 'created_by', 'updated_by'];

    /** draft_json stays the JSON text the person saved: an empty object of it must never come back as an empty list. */
    protected $casts = ['draft_version' => 'integer'];

    public function revisions(): HasMany
    {
        return $this->hasMany(Video3DStudioRevision::class, 'studio_id')->orderByDesc('revision');
    }

    public function renders(): HasMany
    {
        return $this->hasMany(Video3DStudioRender::class, 'studio_id')->orderByDesc('created_at');
    }
}
