<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a save of a studio revision froze: the draft, the compiled plans, the pinned model and catalogs. Never updated. */
class Video3DStudioRevision extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'video_3d_studio_revisions';

    protected $fillable = ['studio_id', 'revision', 'draft_version', 'draft_json', 'compiled_json', 'model_json', 'model_sha256', 'pins_json', 'catalogs_json', 'created_by'];

    /** draft_json, compiled_json and model_json stay JSON text: the capture page reads them as documents, where an empty object is not an empty list. */
    protected $casts = ['pins_json' => 'array', 'revision' => 'integer', 'draft_version' => 'integer'];

    public function studio(): BelongsTo
    {
        return $this->belongsTo(Video3DStudio::class, 'studio_id');
    }
}
