<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The execution of a 3D plan revision and the batch that runs the whole film.
 *
 * video_3d_shot_plans gains execution_json (the moto-3d-execution-v1 document of that revision, typed by its schema) and
 * execution_sha256 (the bare hex of its hash). Both are null on every row made before: such a row is read as it always was.
 * An execution is written with the revision it belongs to and never rewritten; a change makes a new revision.
 *
 * video_3d_batches is one run of the whole film of a project (kind 'film'): the request it pinned, its progress, its result
 * or error, and the lease of the one worker that handles it. A repeated click carries the same operation_id, which the
 * unique key keeps to one row per project. The CHECK on status makes a mistyped status an error at write time.
 */
return new class extends Migration
{
    private const CHECK = 'video_3d_batches_status_ck';

    /** @var list<string> every status of a batch (Video3DBatch::STATUSES) */
    private const STATUSES = [
        'pending', 'preparing', 'needs_review', 'ready', 'rendering', 'composing', 'checking', 'succeeded',
        'blocked', 'failed', 'cancelling', 'cancelled', 'stale',
    ];

    public function up(): void
    {
        Schema::table('video_3d_shot_plans', function (Blueprint $table): void {
            $table->json('execution_json')->nullable()->after('plan_sha256');
            $table->char('execution_sha256', 64)->nullable()->after('execution_json');
        });

        Schema::create('video_3d_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('project_id');
            $table->foreign('project_id')->references('id')->on('video_projects')->cascadeOnDelete();
            $table->string('kind', 16)->default('film');
            $table->string('operation_id', 64);
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('admins')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('lock_version')->default(0);
            $table->json('request_json')->nullable();
            $table->char('request_sha256', 64)->nullable();
            $table->json('progress_json')->nullable();
            $table->json('result_json')->nullable();
            $table->json('error_json')->nullable();
            $table->string('claim_token', 64)->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'operation_id']);
            $table->index(['project_id', 'status']);
            $table->index(['status', 'lease_expires_at']);
        });

        DB::statement(
            'ALTER TABLE video_3d_batches ADD CONSTRAINT '.self::CHECK
            ." CHECK (status IN ('".implode("', '", self::STATUSES)."'))",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('video_3d_batches');

        Schema::table('video_3d_shot_plans', function (Blueprint $table): void {
            $table->dropColumn(['execution_json', 'execution_sha256']);
        });
    }
};
