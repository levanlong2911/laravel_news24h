<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - video_3d_studio_revisions.catalogs_json: the camera catalog, the studio catalog (its kits, light sets, looks, materials and
 *   outputs) and the tolerances a revision was compiled with, whole, so a later change of those files never changes what
 *   the revision renders;
 * - video_3d_studio_renders.compiled_json: the plans of the render, compiled again from the frozen draft, model and
 *   catalogs for the output it asks (frame size and rate) and checked for it; the capture page reads only these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('video_3d_studio_revisions', function (Blueprint $table): void {
            $table->longText('catalogs_json')->nullable()->after('pins_json');
        });
        Schema::table('video_3d_studio_renders', function (Blueprint $table): void {
            $table->longText('compiled_json')->nullable()->after('progress_json');
        });
    }

    public function down(): void
    {
        Schema::table('video_3d_studio_renders', function (Blueprint $table): void {
            $table->dropColumn('compiled_json');
        });
        Schema::table('video_3d_studio_revisions', function (Blueprint $table): void {
            $table->dropColumn('catalogs_json');
        });
    }
};
