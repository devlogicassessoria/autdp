<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Visibilidade por usuário e serviço (decisão de 07/12/2026, regras §3 "Visibilidade nas Rotinas"): a gerência escolhe,
 * independente do papel, o que cada pessoa vê de cada serviço nas Rotinas — todas as atividades, só as da carteira
 * dela ou nenhuma. Sem linha = padrão do papel (gerente e visualizador: todas; colaborador: carteira).
 * servicos.grupo agrupa os serviços na tela de configuração (Folha, Guias, 13º salário).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE servicos ADD COLUMN grupo varchar(40) NOT NULL DEFAULT 'Outros'");
        DB::statement("UPDATE servicos SET grupo = CASE
            WHEN codigo = 'folha' THEN 'Folha'
            WHEN codigo IN ('fgts', 'inss', 'dctf') THEN 'Guias'
            WHEN codigo IN ('d13a', 'f13a', 'd13b', 'i13b', 'f13b') THEN '13º salário'
            ELSE 'Outros' END");

        DB::statement("CREATE TABLE usuario_visibilidade (
            usuario_id      bigint NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
            servico_codigo  varchar(10) NOT NULL REFERENCES servicos(codigo),
            escopo          varchar(10) NOT NULL CHECK (escopo IN ('todas', 'carteira', 'nenhuma')),
            atualizado_em   timestamptz NOT NULL DEFAULT now(),
            PRIMARY KEY (usuario_id, servico_codigo)
        )");
        DB::statement('CREATE INDEX usuario_visibilidade_servico_codigo_idx ON usuario_visibilidade (servico_codigo)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE usuario_visibilidade');
        DB::statement('ALTER TABLE servicos DROP COLUMN grupo');
    }
};
