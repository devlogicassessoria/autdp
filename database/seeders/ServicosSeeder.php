<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de serviços e etapas (database/seeds/servicos.sql).
 */
class ServicosSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('dp.servicos')->exists()) {
            $this->command?->warn('dp.servicos já tem dados — ServicosSeeder ignorado.');

            return;
        }

        DB::unprepared(file_get_contents(database_path('seeds/servicos.sql')));
    }
}
