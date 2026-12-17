<?php

namespace App\Models;

use App\Video\Moto3D\MotoEnvironmentBuilder;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One revision of the built environment of one place of a Phase 5 run: its manifest with the state of every background
 * of that place and, from a builder whose environments have cameras, one camera for each of them. A revision is never rewritten once ready; the one in use is the one the
 * approval of the text names (LocationSourceService), never the newest.
 */
class Video3DEnvironment extends Model
{
    use HasUuids;

    /** @var string its geometry is being built by the run its run_token names */
    public const STATUS_BUILDING = 'building';

    /** @var string built and checked, waiting for a person */
    public const STATUS_READY = 'ready';

    /** @var string a person approved it with the text it was built from */
    public const STATUS_APPROVED = 'approved';

    /** @var string it could not be built, or its run was closed */
    public const STATUS_FAILED = 'failed';

    /** @var list<string> the statuses of a revision that may be looked at, approved or used */
    public const USABLE = [self::STATUS_READY, self::STATUS_APPROVED];

    protected $table = 'video_3d_environments';

    protected $fillable = [
        'project_id', 'locations_stage_id', 'location_key', 'revision', 'status', 'source_sha256', 'catalog_sha256', 'builder_version',
        'manifest_sha256', 'manifest_json', 'cameras_json', 'assumptions_json', 'issues_json', 'operation_id', 'operation_payload_hash',
        'run_token', 'created_by', 'approved_by', 'approved_at',
    ];

    protected $casts = [
        'revision' => 'integer',
        'assumptions_json' => 'array',
        'issues_json' => 'array',
        'approved_at' => 'datetime',
    ];

    /** @return array<string, mixed> MotoEnvironmentBuilder::build()['manifest'] */
    public function manifest(): array
    {
        return (array) json_decode((string) $this->manifest_json, true);
    }

    /** @return array<string, array<string, mixed>> the camera of every background of the place, by background; empty in an environment whose builder makes none (MotoEnvironmentBuilder::hasCameras()) */
    public function cameras(): array
    {
        return (array) json_decode((string) $this->cameras_json, true);
    }

    /**
     * @param  ?list<string>  $backgrounds  the backgrounds the source of the place asks for, an empty list for a place seen without a plate; null asks the row alone
     * @return bool whether the stored manifest is still the one its hash was taken from, its backgrounds are the ones of the source, and every one of them has its own camera, whole, and no other camera is stored. Where the builder of the row makes no camera none may be stored, and every background must have its whole state instead
     */
    public function intact(?array $backgrounds = null): bool
    {
        if (! is_string($this->manifest_json) || ! is_string($this->manifest_sha256) || ! hash_equals($this->manifest_sha256, CanonicalJson::hashString($this->manifest_json))) {
            return false;
        }

        $cameras = json_decode((string) $this->cameras_json, true);

        if (! is_array($cameras)) {
            return false;
        }

        $manifest = $this->manifest();
        $kept = array_map('strval', array_keys((array) ($manifest['backgrounds'] ?? [])));

        if (! MotoEnvironmentBuilder::hasCameras((string) $this->builder_version)) {
            return $cameras === [] && ($backgrounds === null || self::same($kept, $backgrounds)) && MotoEnvironmentBuilder::wholeStates($manifest, (string) $this->location_key);
        }

        $seen = array_map('strval', array_keys($cameras));
        sort($kept);
        sort($seen);

        if ($seen !== $kept) {
            return false;
        }

        if ($backgrounds !== null) {
            sort($backgrounds);

            if ($seen !== $backgrounds) {
                return false;
            }
        }

        foreach ($cameras as $background => $camera) {
            if (! is_array($camera) || ($camera['background_id'] ?? null) !== (string) $background || ! hash_equals(MotoEnvironmentBuilder::cameraHash($camera), (string) ($camera['sha256'] ?? ''))) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $a @param list<string> $b @return bool whether the two lists hold the same ids */
    private static function same(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }

    public function project()
    {
        return $this->belongsTo(VideoProject::class, 'project_id');
    }

    /** The Phase 5 run whose floor plan it was built from. */
    public function stage()
    {
        return $this->belongsTo(VideoPlanningStage::class, 'locations_stage_id');
    }
}
