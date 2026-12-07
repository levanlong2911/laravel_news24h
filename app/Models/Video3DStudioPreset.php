<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A camera shot a person saved over a preset of the camera catalog: the base preset and the settings over it. */
class Video3DStudioPreset extends Model
{
    use HasUuids;

    protected $table = 'video_3d_studio_presets';

    protected $fillable = ['admin_id', 'label', 'base', 'settings_json', 'catalog_version'];

    protected $casts = ['settings_json' => 'array'];
}
