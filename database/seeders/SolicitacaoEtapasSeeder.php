<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Checklists das solicitações por demanda (database/seeds/solicitacao_etapas.sql).
 */
class SolicitacaoEtapasSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('dp.solicitacao_modelo_etapas')->exists()) {
            $this->command?->warn('dp.solicitacao_modelo_etapas já tem dados — SolicitacaoEtapasSeeder ignorado.');

            return;
        }

        DB::unprepared(file_get_contents(database_path('seeds/solicitacao_etapas.sql')));
    }
}
