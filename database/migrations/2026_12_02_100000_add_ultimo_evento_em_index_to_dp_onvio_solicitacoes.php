<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sino do Onvio: a cada 30s, por tela aberta, conta os avisos com ultimo_evento_em depois do visto do usuário e lê o
 * max(ultimo_evento_em) ao marcar como visto. O índice atende os dois (e a ordenação da lista do sino).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS onvio_solicitacoes_ultimo_evento_em_idx ON onvio_solicitacoes (ultimo_evento_em)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS onvio_solicitacoes_ultimo_evento_em_idx');
    }
};
