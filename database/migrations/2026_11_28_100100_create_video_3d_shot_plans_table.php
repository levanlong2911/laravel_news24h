<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The 3D motion plan of one shot of a project (Moto3DShotPlan@1.0.0), one row per revision of that shot.
 *
 * shot_id is the id of the shot in the approved shot plan (SCnn_SHnn), not a video_shots row. A plan is built on one
 * revision of the 3D model (model_id) and pins it again inside plan_json with its hash. The plan in use for a shot is the
 * one row of that project and shot with is_selected, written only by a selection that holds the rows of the shot and checks
 * lock_version. The CHECK on status makes a mistyped status an error at write time.
 */
return new class extends Migration
{
    private const CHECK = 'video_3d_shot_plans_status_ck';

    public function up(): void
    {
        Schema::create('video_3d_shot_plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->foreign('project_id')->references('id')->on('video_projects')->cascadeOnDelete();
            $table->string('shot_id', 32);
            $table->unsignedInteger('revision');
            $table->uuid('model_id');
            $table->foreign('model_id')->references('id')->on('video_3d_models')->cascadeOnDelete();
            $table->string('status', 16)->default('draft');
            $table->string('schema_version', 16);
            $table->json('plan_json')->nullable();
            $table->char('plan_sha256', 64)->nullable();
            $table->string('source_fingerprint', 80)->nullable();
            $table->json('sources_json')->nullable();
            $table->uuid('stage_id')->nullable();
            $table->foreign('stage_id')->references('id')->on('video_planning_stages')->nullOnDelete();
            $table->uuid('based_on_id')->nullable();
            $table->foreign('based_on_id')->references('id')->on('video_3d_shot_plans')->nullOnDelete();
            $table->text('feedback')->nullable();
            $table->json('validation_json')->nullable();
            $table->boolean('is_selected')->default(false);
            $table->timestamp('selected_at')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->uuid('approved_by')->nullable();
            $table->foreign('approved_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'shot_id', 'revision']);
            $table->index(['project_id', 'shot_id', 'is_selected']);
            $table->index(['project_id', 'status']);
        });

        DB::statement(
            'ALTER TABLE video_3d_shot_plans ADD CONSTRAINT '.self::CHECK
            ." CHECK (status IN ('draft', 'running', 'proposed', 'approved', 'superseded', 'failed', 'stale'))",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('video_3d_shot_plans');
    }
};
