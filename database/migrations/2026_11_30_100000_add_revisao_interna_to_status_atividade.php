<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Novo status "revisão interna" (decisão de 30/11/2026, regras §3): entre aguardando documentação e concluída.
 * Vale para registros e solicitações (o enum status_atividade é compartilhado). Não é status final.
 */
return new class extends Migration
{
    /**
     * ALTER TYPE ... ADD VALUE não pode rodar dentro de transação no Postgres < 12, e mesmo no 12+ o valor novo
     * só pode ser usado depois do COMMIT. Fora de transação evita as duas coisas.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        // IF NOT EXISTS: o tipo sobrevive ao migrate:fresh (que só apaga tabelas), como no schema de teste.
        DB::statement("ALTER TYPE status_atividade ADD VALUE IF NOT EXISTS 'revisao_interna' BEFORE 'concluida'");
    }

    public function down(): void
    {
        // Sem efeito, de propósito: o Postgres não remove valor de enum (seria preciso recriar o tipo e as colunas
        // que o usam) e este down() não altera dados.
        // ATENÇÃO antes de voltar para o código anterior: mova as linhas em 'revisao_interna' (registros e
        // solicitações) para 'em_andamento', pela aplicação e com linha em historico (CLAUDE.md, regra 7).
        // O código anterior não conhece o status: RegistroDp (conferência com o Acessórias) recusa status
        // desconhecido e as telas não teriam como exibi-lo nem editá-lo.
    }
};
