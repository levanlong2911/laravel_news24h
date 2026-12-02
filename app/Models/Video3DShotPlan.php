<?php

namespace App\Models;

use App\Video\Moto3D\Moto3DStructure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One revision of the 3D motion plan of one shot (Moto3DShotPlan@1.0.0). shot_id is the id of the shot in the approved shot
 * plan (SCnn_SHnn); model_id the 3D model revision it is built on. The plan in use for a shot is the row of that project and
 * shot with is_selected. Statuses are those of Video3DModel. execution_json is the execution of the revision
 * (moto-3d-execution-v1) with execution_sha256, the bare hex of its hash; both are null on a revision without one.
 */
class Video3DShotPlan extends Model
{
    use HasUuids;

    /** @var string */
    public const STATUS_DRAFT = Video3DModel::STATUS_DRAFT;

    /** @var string */
    public const STATUS_RUNNING = Video3DModel::STATUS_RUNNING;

    /** @var string */
    public const STATUS_PROPOSED = Video3DModel::STATUS_PROPOSED;

    /** @var string */
    public const STATUS_APPROVED = Video3DModel::STATUS_APPROVED;

    /** @var string */
    public const STATUS_SUPERSEDED = Video3DModel::STATUS_SUPERSEDED;

    /** @var string */
    public const STATUS_FAILED = Video3DModel::STATUS_FAILED;

    /** @var string */
    public const STATUS_STALE = Video3DModel::STATUS_STALE;

    /** @var list<string> */
    public const STATUSES = Video3DModel::STATUSES;

    /** @var list<string> */
    public const STALEABLE_STATUSES = Video3DModel::STALEABLE_STATUSES;

    protected $table = 'video_3d_shot_plans';

    protected $fillable = [
        'project_id', 'shot_id', 'revision', 'model_id', 'status', 'schema_version', 'plan_json', 'plan_sha256',
        'execution_json', 'execution_sha256', 'source_fingerprint', 'sources_json', 'stage_id', 'based_on_id', 'feedback',
        'validation_json', 'is_selected', 'selected_at', 'lock_version', 'approved_by', 'approved_at', 'created_by',
    ];

    protected $casts = [
        'revision' => 'integer',
        'plan_json' => 'array',
        'execution_json' => 'array',
        'sources_json' => 'array',
        'validation_json' => 'array',
        'is_selected' => 'boolean',
        'lock_version' => 'integer',
        'selected_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    /**
     * @param  mixed  $value  the document of the plan as PHP arrays, or null
     * @return void the column stores the document typed by its schema (Moto3DStructure::plan()): an empty object of the schema as {}, an empty list as []; written under Moto3DStructure::JSON, so 1.0 stays 1.0. Reading gives the arrays back (the array cast), number for number, and plan_sha256 taken from the arrays before they were stored is the hash of the arrays read back
     */
    public function setPlanJsonAttribute(mixed $value): void
    {
        $this->attributes['plan_json'] = $value === null ? null : Moto3DStructure::encode(Moto3DStructure::plan($value));
    }

    /**
     * @param  mixed  $value  the execution document of the revision (moto-3d-execution-v1) as PHP arrays, or null for a revision without one
     * @return void the column stores the document typed by its schema (Moto3DStructure::execution()): an empty object of the schema as {}, an empty list as []; written under Moto3DStructure::JSON, so 1.0 stays 1.0. Reading gives the arrays back (the array cast), and execution_sha256 taken from the arrays before they were stored is the hash of the arrays read back. A revision is written with its execution once: the repository never rewrites it
     */
    public function setExecutionJsonAttribute(mixed $value): void
    {
        $this->attributes['execution_json'] = $value === null ? null : Moto3DStructure::encode(Moto3DStructure::execution($value));
    }

    public function project()
    {
        return $this->belongsTo(VideoProject::class, 'project_id');
    }

    /** The 3D model revision the plan is built on. */
    public function vehicleModel()
    {
        return $this->belongsTo(Video3DModel::class, 'model_id');
    }

    /** The AI run in video_planning_stages that proposed what the sources of the shot do not give. */
    public function stage()
    {
        return $this->belongsTo(VideoPlanningStage::class, 'stage_id');
    }

    /** The revision this one was made from by a requested fix. */
    public function basedOn()
    {
        return $this->belongsTo(self::class, 'based_on_id');
    }

    public function approver()
    {
        return $this->belongsTo(Admin::class, 'approved_by');
    }

    public function creator()
    {
        return $this->belongsTo(Admin::class, 'created_by');
    }
}
