<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The 3D animation studio of a project (Video3DStudioService):
 * - video_3d_studios: a build the person edits — its draft (format studio-draft) and draft_version, which every save must
 *   name, so two edits never overwrite each other silently;
 * - video_3d_studio_revisions: what a save of a revision froze — the draft, the plans the server compiled from it, the 3D
 *   model and the catalogs it pinned (by sha256); a revision is never changed afterwards;
 * - video_3d_studio_presets: camera shots a person saved over a preset of the camera catalog (theirs only);
 * - video_3d_studio_renders: the renders of a revision; request_key (revision, output, scope) with attempt keeps a retry
 *   from making a second file while one is queued, running or done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_3d_studios', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->foreign('project_id')->references('id')->on('video_projects')->cascadeOnDelete();
            $table->string('title', 160);
            $table->json('draft_json');
            $table->unsignedInteger('draft_version')->default(1);
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->uuid('updated_by')->nullable();
            $table->foreign('updated_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'updated_at']);
        });

        Schema::create('video_3d_studio_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('studio_id');
            $table->foreign('studio_id')->references('id')->on('video_3d_studios')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedInteger('draft_version');
            $table->json('draft_json');
            $table->json('compiled_json');
            $table->json('model_json');
            $table->char('model_sha256', 64);
            $table->json('pins_json');
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['studio_id', 'revision']);
        });

        Schema::create('video_3d_studio_presets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('admin_id');
            $table->foreign('admin_id')->references('id')->on('admins')->cascadeOnDelete();
            $table->string('label', 120);
            $table->string('base', 64);
            $table->json('settings_json');
            $table->string('catalog_version', 32);
            $table->timestamps();
            $table->unique(['admin_id', 'label']);
        });

        Schema::create('video_3d_studio_renders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('studio_id');
            $table->foreign('studio_id')->references('id')->on('video_3d_studios')->cascadeOnDelete();
            $table->uuid('revision_id');
            $table->foreign('revision_id')->references('id')->on('video_3d_studio_revisions')->cascadeOnDelete();
            $table->string('output_id', 32);
            $table->string('scope', 8);
            $table->char('request_key', 64);
            $table->unsignedInteger('attempt')->default(1);
            $table->string('status', 16)->default('queued');
            $table->json('progress_json')->nullable();
            $table->text('error')->nullable();
            $table->string('file_path', 255)->nullable();
            $table->char('file_sha256', 64)->nullable();
            $table->unsignedInteger('frames')->nullable();
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['request_key', 'attempt']);
            $table->index(['studio_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_3d_studio_renders');
        Schema::dropIfExists('video_3d_studio_presets');
        Schema::dropIfExists('video_3d_studio_revisions');
        Schema::dropIfExists('video_3d_studios');
    }
};
