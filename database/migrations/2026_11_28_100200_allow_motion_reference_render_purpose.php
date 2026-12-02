<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A 3D motion reference video ("Video tham chiếu chuyển động") is a row of video_renders of its own purpose,
 * 'motion_reference' (16 characters: the width of the column).
 *
 * It shares the shot and the attempt numbers of the clips of that shot, so the purpose alone keeps it out of the film:
 * every query of production clips, of the clip in use, of claims, polls and lease recovery reads 'production' or leaves
 * 'motion_reference' out (VideoRenderRepository). The CHECK of 2026_09_15_140000 is widened, never removed: a mistyped
 * purpose stays an error at write time.
 *
 * Rolling back while a motion reference row exists is refused: the narrower CHECK cannot hold those rows.
 */
return new class extends Migration
{
    private const CHECK = 'video_renders_execution_purpose_ck';

    public function up(): void
    {
        if ($this->checkExists(self::CHECK)) {
            DB::statement('ALTER TABLE video_renders DROP CONSTRAINT '.self::CHECK);
        }

        DB::statement(
            'ALTER TABLE video_renders ADD CONSTRAINT '.self::CHECK
            ." CHECK (execution_purpose IN ('production', 'canary', 'motion_reference'))",
        );
    }

    public function down(): void
    {
        if (DB::table('video_renders')->where('execution_purpose', 'motion_reference')->exists()) {
            throw new RuntimeException('video_renders still holds motion_reference rows; the CHECK of execution_purpose keeps motion_reference until they are removed.');
        }

        if ($this->checkExists(self::CHECK)) {
            DB::statement('ALTER TABLE video_renders DROP CONSTRAINT '.self::CHECK);
        }

        DB::statement(
            'ALTER TABLE video_renders ADD CONSTRAINT '.self::CHECK
            ." CHECK (execution_purpose IN ('production', 'canary'))",
        );
    }

    private function checkExists(string $name): bool
    {
        return DB::selectOne(
            'SELECT CONSTRAINT_NAME
             FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND CONSTRAINT_NAME = ?',
            [$name],
        ) !== null;
    }
};
