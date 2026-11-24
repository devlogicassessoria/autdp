<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ENUMS = [
        'tipo_folha' => ['variavel', 'fixa', 'domestica', 'prolabore', 'sem_folha'],
        'papel_usuario' => ['gerente', 'colaborador', 'visualizador'],
        'status_atividade' => ['pendente', 'aguardando_documentacao', 'em_andamento', 'concluida', 'suspensa', 'nao_aplicavel'],
        'status_competencia' => ['aberta', 'fechada'],
        'tipo_solicitacao' => ['admissao', 'ferias', 'rescisao', 'decimo_terceiro', 'afastamento', 'rubricas', 'outra'],
    ];

    public function up(): void
    {
        // Os objetos vão para o schema da conexão (DB_SCHEMA: logic_dp; testes: logic_dp_test),
        // criado antes das migrations por php artisan dp:criar-schema.
        // Idempotente: migrate:fresh (e RefreshDatabase) remove tabelas mas não os tipos.
        foreach (self::ENUMS as $nome => $valores) {
            $lista = implode(', ', array_map(fn ($v) => "'{$v}'", $valores));
            DB::statement("DO $$ BEGIN CREATE TYPE {$nome} AS ENUM ({$lista}); EXCEPTION WHEN duplicate_object THEN NULL; END $$");
        }
    }

    public function down(): void
    {
        DB::statement('DROP TYPE IF EXISTS tipo_solicitacao');
        DB::statement('DROP TYPE IF EXISTS status_competencia');
        DB::statement('DROP TYPE IF EXISTS status_atividade');
        DB::statement('DROP TYPE IF EXISTS papel_usuario');
        DB::statement('DROP TYPE IF EXISTS tipo_folha');
    }
};
