<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tipo de folha da empresa no momento da abertura: congela prazo e etapas do registro
 * mesmo que o cadastro mude com a competência aberta.
 */
return new class extends Migration
{
    // A view usa r.*, expandido na criação: precisa ser recriada para incluir a coluna nova.
    private const VIEW = <<<'SQL'
        CREATE VIEW dp.v_registros_situacao AS
        SELECT r.*,
               CASE WHEN r.status IN ('concluida', 'nao_aplicavel', 'suspensa') THEN r.status::text
                    WHEN r.prazo IS NOT NULL AND r.prazo < current_date THEN 'em_atraso'
                    ELSE r.status::text END AS situacao
        FROM dp.registros r
        SQL;

    public function up(): void
    {
        DB::statement('DROP VIEW dp.v_registros_situacao');
        DB::statement('ALTER TABLE dp.registros ADD COLUMN tipo_folha dp.tipo_folha');
        DB::statement('UPDATE dp.registros r SET tipo_folha = e.tipo_folha FROM dp.empresas e WHERE e.id = r.empresa_id');
        DB::statement('ALTER TABLE dp.registros ALTER COLUMN tipo_folha SET NOT NULL');
        DB::statement(self::VIEW);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW dp.v_registros_situacao');
        DB::statement('ALTER TABLE dp.registros DROP COLUMN tipo_folha');
        DB::statement(self::VIEW);
    }
};
