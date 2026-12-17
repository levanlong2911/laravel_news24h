<?php

namespace Database\Seeders;

/**
 * Seeds the moto release moto-current-db-20261216-environment-v1: the data files of the releases it extends (the kept
 * baseline moto-current-db-20261209, the cruiser revisions and story-world-v1 to v3) and the Phase 5 revision with
 * floor plans it adds, with its schema and links (data/ai_phases_moto_environment_v1.php). The rules are AiPhaseSeeder's:
 * a stored row is never changed, a conflicting one stops the run with nothing written, and a second run finds every row
 * and writes nothing. No project is moved to the release here, and the default release stays what it is.
 *
 * php artisan db:seed --class=MotoEnvironmentV1Seeder
 */
class MotoEnvironmentV1Seeder extends AiPhaseSeeder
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
            __DIR__.'/data/ai_phases_moto_environment_v1.php',
        ];
    }
}
