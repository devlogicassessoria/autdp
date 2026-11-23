<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Carga inicial de feriados 2026–2027 (database/seeds/feriados.sql).
 * Depois disso a gerência mantém a tabela pela tela.
 */
class FeriadosSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('dp.feriados')->exists()) {
            $this->command?->warn('dp.feriados já tem dados — FeriadosSeeder ignorado.');

            return;
        }

        DB::unprepared(file_get_contents(database_path('seeds/feriados.sql')));
    }
}
