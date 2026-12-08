<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Novo cargo "auditor" (decisão de 08/12/2026, regras §3 "Auditoria"): confere o que já foi revisado nas empresas
 * de que é auditor — marca "Auditado" e devolve; não edita a atividade.
 */
return new class extends Migration
{
    /** ALTER TYPE ... ADD VALUE: o valor novo só pode ser usado depois do COMMIT (ver a migration de revisao_interna). */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("ALTER TYPE papel_usuario ADD VALUE IF NOT EXISTS 'auditor' AFTER 'colaborador'");
    }

    public function down(): void
    {
        // Sem efeito, de propósito: o Postgres não remove valor de enum. Antes de voltar ao código anterior, troque
        // o cargo dos auditores (dp:usuario alterar --papel=visualizador), com histórico.
    }
};
