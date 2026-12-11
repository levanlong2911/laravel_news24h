<?php

namespace Database\Seeders;

/**
 * Seeds only the kept moto release moto-current-db-20261209: its 17 pinned phase revisions, their schema links and the
 * schemas they name, with the ids and hashes of the confirmed DB, from data/moto_current_db_20261209.php alone. The
 * rules are AiPhaseSeeder's: a stored row is never changed, a conflicting one stops the run with nothing written.
 *
 * php artisan db:seed --class=MotoCurrentDbSeeder
 */
class MotoCurrentDbSeeder extends AiPhaseSeeder
{
    /** @return list<string> */
    protected function dataFiles(): array
    {
        return [__DIR__.'/data/moto_current_db_20261209.php'];
    }
}
