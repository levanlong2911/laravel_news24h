<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The built environment of one place of a Phase 5 run (moto-locations-v7), one row per revision, with one camera for
 * each background of that place.
 *
 * An environment lives before any shot: it is built from the floor plan of the text, looked at, and approved together
 * with the text (video-projects.locations-approve-layout). Once ready its manifest, cameras and hashes are never
 * rewritten; a fix is a new revision. Which revision is in use is not told here: the approval of the text names it, so
 * that a newer build changes nothing until a person approves it. manifest_json and cameras_json are the canonical JSON
 * texts themselves (CanonicalJson::encode()), kept as text so that the hash of the column is the hash of the manifest.
 */
return new class extends Migration
{
    private const CHECK = 'video_3d_environments_status_ck';

    public function up(): void
    {
        Schema::create('video_3d_environments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->foreign('project_id')->references('id')->on('video_projects')->cascadeOnDelete();
            $table->uuid('locations_stage_id');
            $table->foreign('locations_stage_id')->references('id')->on('video_planning_stages')->cascadeOnDelete();
            $table->string('location_key', 16);
            $table->unsignedInteger('revision');
            $table->string('status', 16)->default('building');
            $table->string('source_sha256', 80);
            $table->string('catalog_sha256', 80);
            $table->string('builder_version', 64);
            $table->string('manifest_sha256', 80)->nullable();
            $table->longText('manifest_json')->nullable();
            $table->longText('cameras_json')->nullable();
            $table->json('assumptions_json')->nullable();
            $table->json('issues_json')->nullable();
            $table->uuid('operation_id');
            $table->string('operation_payload_hash', 80);
            $table->uuid('run_token');
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->uuid('approved_by')->nullable();
            $table->foreign('approved_by')->references('id')->on('admins')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'locations_stage_id', 'location_key', 'revision'], 'video_3d_environments_revision_uq');
            $table->index(['project_id', 'locations_stage_id', 'location_key', 'source_sha256'], 'video_3d_environments_source_ix');
            $table->index(['project_id', 'operation_id'], 'video_3d_environments_operation_ix');
        });

        DB::statement(
            'ALTER TABLE video_3d_environments ADD CONSTRAINT '.self::CHECK
            ." CHECK (status IN ('building', 'ready', 'approved', 'failed'))",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('video_3d_environments');
    }
};
