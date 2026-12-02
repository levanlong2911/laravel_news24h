<?php

namespace App\Models;

use App\Video\Moto3D\Moto3DStructure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of the whole 3D film of a project: it reuses the plan revisions and the renders of each shot and keeps only what
 * the run itself decides. operation_id is the id of the click that started it, unique per project, so a repeated click
 * finds the same run. request_json is the request it pinned (with request_sha256), progress_json what it has done so far,
 * result_json and error_json how it ended. claim_token and lease_expires_at name the one worker that handles it now; a
 * claim, a renewal, a release, a cancel request and every change of status are conditional updates of the repository
 * (Video3DBatchRepositoryInterface), never a plain save.
 */
class Video3DBatch extends Model
{
    use HasUuids;

    /** @var string the run of the whole film */
    public const KIND_FILM = 'film';

    /** @var string made, no work started yet */
    public const STATUS_PENDING = 'pending';

    /** @var string the plans and executions the run needs are being gathered and checked */
    public const STATUS_PREPARING = 'preparing';

    /** @var string prepared; waiting for a person to approve the revisions it lists */
    public const STATUS_NEEDS_REVIEW = 'needs_review';

    /** @var string a person approved it; the renders have not started */
    public const STATUS_READY = 'ready';

    /** @var string the shots are being rendered */
    public const STATUS_RENDERING = 'rendering';

    /** @var string the timeline file is being made from the shot renders */
    public const STATUS_COMPOSING = 'composing';

    /** @var string the shot reports and the files are being checked */
    public const STATUS_CHECKING = 'checking';

    /** @var string every shot and the timeline file passed their checks */
    public const STATUS_SUCCEEDED = 'succeeded';

    /** @var string a source, a performance or a content conflict stops it */
    public const STATUS_BLOCKED = 'blocked';

    /** @var string a technical error it could not get past */
    public const STATUS_FAILED = 'failed';

    /** @var string a cancel was requested; the renders it started are being stopped */
    public const STATUS_CANCELLING = 'cancelling';

    /** @var string cancelled */
    public const STATUS_CANCELLED = 'cancelled';

    /** @var string a source or a pinned revision changed after it was prepared */
    public const STATUS_STALE = 'stale';

    /** @var list<string> every status the CHECK of the table allows */
    public const STATUSES = [
        self::STATUS_PENDING, self::STATUS_PREPARING, self::STATUS_NEEDS_REVIEW, self::STATUS_READY, self::STATUS_RENDERING,
        self::STATUS_COMPOSING, self::STATUS_CHECKING, self::STATUS_SUCCEEDED, self::STATUS_BLOCKED, self::STATUS_FAILED,
        self::STATUS_CANCELLING, self::STATUS_CANCELLED, self::STATUS_STALE,
    ];

    /** @var list<string> the statuses no worker acts on any more: entering one ends the lease and sets finished_at */
    public const TERMINAL = [self::STATUS_SUCCEEDED, self::STATUS_BLOCKED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_STALE];

    /** @var list<string> the statuses a worker takes a batch in (claim(), claimable()); needs_review waits for a person and is never claimed */
    public const CLAIMABLE = [
        self::STATUS_PENDING, self::STATUS_PREPARING, self::STATUS_READY, self::STATUS_RENDERING, self::STATUS_COMPOSING,
        self::STATUS_CHECKING, self::STATUS_CANCELLING,
    ];

    protected $table = 'video_3d_batches';

    protected $fillable = [
        'project_id', 'kind', 'operation_id', 'created_by', 'status', 'lock_version', 'request_json', 'request_sha256',
        'progress_json', 'result_json', 'error_json', 'claim_token', 'lease_expires_at', 'cancel_requested_at',
        'started_at', 'finished_at',
    ];

    protected $casts = [
        'lock_version' => 'integer',
        'request_json' => 'array',
        'progress_json' => 'array',
        'result_json' => 'array',
        'error_json' => 'array',
        'lease_expires_at' => 'datetime',
        'cancel_requested_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /**
     * @param  mixed  $value  a value of a JSON column of the batch
     * @return string the JSON the column stores, written the way every 3D document leaves PHP (Moto3DStructure::JSON): 1.0 stays 1.0, so a value read back is the value written, number for number, and a hash taken before it is stored holds after
     */
    protected function asJson($value)
    {
        return Moto3DStructure::encode($value);
    }

    /** @return bool whether no worker acts on the batch any more */
    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }

    public function project()
    {
        return $this->belongsTo(VideoProject::class, 'project_id');
    }

    public function creator()
    {
        return $this->belongsTo(Admin::class, 'created_by');
    }
}
