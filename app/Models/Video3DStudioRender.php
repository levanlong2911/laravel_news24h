<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One render of a studio revision: one output preset, the whole build or one scene. */
class Video3DStudioRender extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** @var list<string> the states a request with the same key returns instead of starting another render */
    public const LIVE = [self::QUEUED, self::RUNNING, self::SUCCEEDED];

    protected $table = 'video_3d_studio_renders';

    protected $fillable = ['studio_id', 'revision_id', 'output_id', 'scope', 'request_key', 'attempt', 'status', 'progress_json', 'compiled_json', 'error', 'file_path', 'file_sha256', 'frames', 'created_by', 'started_at', 'finished_at'];

    protected $casts = ['progress_json' => 'array', 'attempt' => 'integer', 'frames' => 'integer', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function revision(): BelongsTo
    {
        return $this->belongsTo(Video3DStudioRevision::class, 'revision_id');
    }

    public function studio(): BelongsTo
    {
        return $this->belongsTo(Video3DStudio::class, 'studio_id');
    }
}
