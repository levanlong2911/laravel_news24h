<?php

namespace Database\Seeders;

/**
 * Seeds the moto release moto-current-db-20261210-cruiser-v1: the kept baseline moto-current-db-20261209 (its 17
 * pinned revisions, their schema links and schemas, from data/moto_current_db_20261209.php) and the two revisions
 * the new release adds with their reused schema links (data/ai_phases_moto_cruiser_style_v1.php). The rules are
 * AiPhaseSeeder's: a stored row is never changed, a conflicting one stops the run with nothing written, and a second
 * run finds every row and writes nothing.
 *
 * php artisan db:seed --class=MotoCruiserStyleSeeder
 */
class MotoCruiserStyleSeeder extends AiPhaseSeeder
{
    /** @return list<string> */
    protected function dataFiles(): array
    {
        return [
            __DIR__.'/data/moto_current_db_20261209.php',
            __DIR__.'/data/ai_phases_moto_cruiser_style_v1.php',
        ];
    }
}
