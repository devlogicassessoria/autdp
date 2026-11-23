<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Situação efetiva (inclui "em_atraso" calculado). Status finais nunca ficam em atraso.
        DB::statement(<<<'SQL'
            CREATE VIEW dp.v_registros_situacao AS
            SELECT r.*,
                   CASE WHEN r.status IN ('concluida', 'nao_aplicavel', 'suspensa') THEN r.status::text
                        WHEN r.prazo IS NOT NULL AND r.prazo < current_date THEN 'em_atraso'
                        ELSE r.status::text END AS situacao
            FROM dp.registros r
            SQL);

        DB::statement(<<<'SQL'
            CREATE VIEW dp.v_pendencias_onvio AS
            SELECT s.*, e.id AS empresa_id
            FROM integracao.onvio_solicitacoes s
            LEFT JOIN dp.empresas e ON s.cliente_ok AND e.codigo = s.cod_cliente
            WHERE s.status <> 'Concluída'
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS dp.v_pendencias_onvio');
        DB::statement('DROP VIEW IF EXISTS dp.v_registros_situacao');
    }
};
