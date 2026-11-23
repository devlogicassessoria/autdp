<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ENUMS = [
        'dp.tipo_folha' => ['variavel', 'fixa', 'domestica', 'prolabore', 'sem_folha'],
        'dp.papel_usuario' => ['gerente', 'colaborador', 'visualizador'],
        'dp.status_atividade' => ['pendente', 'aguardando_documentacao', 'em_andamento', 'concluida', 'suspensa', 'nao_aplicavel'],
        'dp.status_competencia' => ['aberta', 'fechada'],
        'dp.tipo_solicitacao' => ['admissao', 'ferias', 'rescisao', 'decimo_terceiro', 'afastamento', 'rubricas', 'outra'],
    ];

    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS dp');
        DB::statement('CREATE SCHEMA IF NOT EXISTS integracao');

        // Idempotente: migrate:fresh (e RefreshDatabase) remove tabelas mas não os tipos.
        foreach (self::ENUMS as $nome => $valores) {
            $lista = implode(', ', array_map(fn ($v) => "'{$v}'", $valores));
            DB::statement("DO $$ BEGIN CREATE TYPE {$nome} AS ENUM ({$lista}); EXCEPTION WHEN duplicate_object THEN NULL; END $$");
        }
    }

    public function down(): void
    {
        DB::statement('DROP TYPE IF EXISTS dp.tipo_solicitacao');
        DB::statement('DROP TYPE IF EXISTS dp.status_competencia');
        DB::statement('DROP TYPE IF EXISTS dp.status_atividade');
        DB::statement('DROP TYPE IF EXISTS dp.papel_usuario');
        DB::statement('DROP TYPE IF EXISTS dp.tipo_folha');
        DB::statement('DROP SCHEMA IF EXISTS integracao');
        DB::statement('DROP SCHEMA IF EXISTS dp');
    }
};
