<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The 3D model of the vehicle of a project (Moto3DModel@1.0.0), one row per revision.
 *
 * A revision is a business record: its manifest, the sources it was built from (sources_json, source_fingerprint) and its
 * GLB export are never rewritten once proposed; a fix is a new revision that names the one it was made from (based_on_id).
 * The revision in use is the one row of the project with is_selected, written only by a selection that holds the rows of the
 * project and checks lock_version. The CHECK on status makes a mistyped status an error at write time instead of a row no
 * screen ever lists.
 */
return new class extends Migration
{
    private const CHECK = 'video_3d_models_status_ck';

    public function up(): void
    {
        Schema::create('video_3d_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->foreign('project_id')->references('id')->on('video_projects')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('status', 16)->default('draft');
            $table->string('schema_version', 16);
            $table->json('manifest_json')->nullable();
            $table->char('model_sha256', 64)->nullable();
            $table->string('source_fingerprint', 80)->nullable();
            $table->json('sources_json')->nullable();
            $table->uuid('stage_id')->nullable();
            $table->foreign('stage_id')->references('id')->on('video_planning_stages')->nullOnDelete();
            $table->uuid('based_on_id')->nullable();
            $table->foreign('based_on_id')->references('id')->on('video_3d_models')->nullOnDelete();
            $table->text('feedback')->nullable();
            $table->json('validation_json')->nullable();
            $table->string('glb_path', 255)->nullable();
            $table->char('glb_sha256', 64)->nullable();
            $table->json('previews_json')->nullable();
            $table->boolean('is_selected')->default(false);
            $table->timestamp('selected_at')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->uuid('approved_by')->nullable();
            $table->foreign('approved_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'revision']);
            $table->index(['project_id', 'is_selected']);
            $table->index(['project_id', 'status']);
        });

        DB::statement(
            'ALTER TABLE video_3d_models ADD CONSTRAINT '.self::CHECK
            ." CHECK (status IN ('draft', 'running', 'proposed', 'approved', 'superseded', 'failed', 'stale'))",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('video_3d_models');
    }
};
