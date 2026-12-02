<?php

namespace App\Models;

use App\Video\Moto3D\Moto3DStructure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One revision of the 3D model of the vehicle of a project (Moto3DModel@1.0.0): the manifest is the one geometry source,
 * the GLB (glb_path, glb_sha256) an export of it. A revision is never rewritten once proposed; the revision in use is the
 * row of the project with is_selected.
 */
class Video3DModel extends Model
{
    use HasUuids;

    /** @var string a row made before its AI run was queued */
    public const STATUS_DRAFT = 'draft';

    /** @var string its AI run or its build is under way */
    public const STATUS_RUNNING = 'running';

    /** @var string built and checked, waiting for a person */
    public const STATUS_PROPOSED = 'proposed';

    /** @var string a person approved it */
    public const STATUS_APPROVED = 'approved';

    /** @var string an approved revision another approved revision replaced */
    public const STATUS_SUPERSEDED = 'superseded';

    /** @var string its run or its build failed */
    public const STATUS_FAILED = 'failed';

    /** @var string a source it was built from changed ("cần cập nhật") */
    public const STATUS_STALE = 'stale';

    /** @var list<string> every status the CHECK of the table allows */
    public const STATUSES = [
        self::STATUS_DRAFT, self::STATUS_RUNNING, self::STATUS_PROPOSED, self::STATUS_APPROVED,
        self::STATUS_SUPERSEDED, self::STATUS_FAILED, self::STATUS_STALE,
    ];

    /** @var list<string> the statuses markStale() turns into stale: the rows a person reviews or uses */
    public const STALEABLE_STATUSES = [self::STATUS_PROPOSED, self::STATUS_APPROVED];

    protected $table = 'video_3d_models';

    protected $fillable = [
        'project_id', 'revision', 'status', 'schema_version', 'manifest_json', 'model_sha256',
        'source_fingerprint', 'sources_json', 'stage_id', 'based_on_id', 'feedback', 'validation_json',
        'glb_path', 'glb_sha256', 'previews_json', 'is_selected', 'selected_at', 'lock_version',
        'approved_by', 'approved_at', 'created_by',
    ];

    protected $casts = [
        'revision' => 'integer',
        'manifest_json' => 'array',
        'sources_json' => 'array',
        'validation_json' => 'array',
        'previews_json' => 'array',
        'is_selected' => 'boolean',
        'lock_version' => 'integer',
        'selected_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    /**
     * @param  mixed  $value  the manifest as PHP arrays, or null
     * @return void the column stores the manifest typed by its schema (Moto3DStructure::model()): an empty object of the schema as {}, an empty list as []. Reading gives the arrays back (the array cast), and model_sha256 is taken from those arrays
     */
    public function setManifestJsonAttribute(mixed $value): void
    {
        $this->attributes['manifest_json'] = $value === null ? null : $this->castAttributeAsJson('manifest_json', Moto3DStructure::model($value));
    }

    public function project()
    {
        return $this->belongsTo(VideoProject::class, 'project_id');
    }

    /** The AI run in video_planning_stages that proposed the missing geometry of this revision. */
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

    public function shotPlans()
    {
        return $this->hasMany(Video3DShotPlan::class, 'model_id');
    }
}
