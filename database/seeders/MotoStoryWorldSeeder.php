<?php

namespace Database\Seeders;

/**
 * Seeds the moto release moto-current-db-20261210-story-world-v1: the kept baseline moto-current-db-20261209 (its 17
 * pinned revisions, their schema links and schemas, from data/moto_current_db_20261209.php), the two revisions of the
 * cruiser release it extends (data/ai_phases_moto_cruiser_style_v1.php) and the three revisions and three schemas the
 * new release adds with their links (data/ai_phases_moto_story_world_v1.php). The rules are AiPhaseSeeder's: a stored
 * row is never changed, a conflicting one stops the run with nothing written, and a second run finds every row and
 * writes nothing. No project is moved to the release here.
 *
 * php artisan db:seed --class=MotoStoryWorldSeeder
 */
class MotoStoryWorldSeeder extends AiPhaseSeeder
{
    /** @return list<string> */
    protected function dataFiles(): array
    {
        return [
            __DIR__.'/data/moto_current_db_20261209.php',
            __DIR__.'/data/ai_phases_moto_cruiser_style_v1.php',
            __DIR__.'/data/ai_phases_moto_story_world_v1.php',
        ];
    }
}
