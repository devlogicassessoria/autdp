<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Consistência de dp.solicitacoes também para quem grava fora da aplicação (ex. integração):
 * sem "não aplicável"; data de conclusão só em concluída; documentação "completa no recebimento"
 * não tem data de completa; concluída nunca com documentação incompleta (regras §5).
 */
return new class extends Migration
{
    private const CHECKS = [
        'solicitacoes_sem_nao_aplicavel' => "status <> 'nao_aplicavel'",
        'solicitacoes_conclusao_so_concluida' => "concluida_em IS NULL OR status = 'concluida'",
        'solicitacoes_completa_sem_data' => 'NOT (documentacao_completa AND documentacao_completa_em IS NOT NULL)',
        'solicitacoes_concluida_documentacao_completa' => "status <> 'concluida' OR documentacao_completa OR documentacao_completa_em IS NOT NULL",
    ];

    public function up(): void
    {
        foreach (self::CHECKS as $nome => $expressao) {
            DB::statement("ALTER TABLE dp.solicitacoes ADD CONSTRAINT {$nome} CHECK ({$expressao})");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CHECKS) as $nome) {
            DB::statement("ALTER TABLE dp.solicitacoes DROP CONSTRAINT IF EXISTS {$nome}");
        }
    }
};
