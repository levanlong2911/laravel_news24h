<?php

namespace Database\Seeders;

/**
 * Seeds the moto release moto-current-db-20261210-story-world-v3: the data files of the releases it extends (the kept
 * baseline moto-current-db-20261209, the cruiser revisions, story-world-v1 and story-world-v2) and the two revisions v3
 * adds with their links (data/ai_phases_moto_story_world_v3.php); the schemas are those of v2. The rules are
 * AiPhaseSeeder's: a stored row is never changed, a conflicting one stops the run with nothing written, and a second run
 * finds every row and writes nothing. No project is moved to the release here.
 *
 * php artisan db:seed --class=MotoStoryWorldV3Seeder
 */
class MotoStoryWorldV3Seeder extends AiPhaseSeeder
{
    /** @return list<string> */
    protected function dataFiles(): array
    {
        return [
            __DIR__.'/data/moto_current_db_20261209.php',
            __DIR__.'/data/ai_phases_moto_cruiser_style_v1.php',
            __DIR__.'/data/ai_phases_moto_story_world_v1.php',
            __DIR__.'/data/ai_phases_moto_story_world_v2.php',
            __DIR__.'/data/ai_phases_moto_story_world_v3.php',
        ];
    }
}
