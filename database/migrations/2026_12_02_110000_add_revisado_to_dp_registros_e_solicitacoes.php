<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Check "Revisado" na revisão interna (decisão de 02/12/2026, regras §3 e §5): quem marcou e quando, em registros e
 * solicitações. Só existe em revisao_interna (marcado nela) ou concluida (fica registrado quem revisou); ao entrar
 * de novo em revisão, ao devolver ou ao sair por outro caminho, a aplicação limpa. Os dois campos andam juntos.
 * Registros e solicitações que já estão em revisão ficam sem revisado (precisam marcar antes de concluir).
 */
return new class extends Migration
{
    // A view usa r.*, expandido na criação: precisa ser recriada para incluir as colunas novas.
    private const VIEW = <<<'SQL'
        CREATE VIEW v_registros_situacao AS
        SELECT r.*,
               CASE WHEN r.status IN ('concluida', 'nao_aplicavel', 'suspensa') THEN r.status::text
                    WHEN r.prazo IS NOT NULL AND r.prazo < current_date THEN 'em_atraso'
                    ELSE r.status::text END AS situacao
        FROM registros r
        SQL;

    public function up(): void
    {
        DB::statement('DROP VIEW v_registros_situacao');
        foreach (['registros', 'solicitacoes'] as $tabela) {
            DB::statement("ALTER TABLE {$tabela} ADD COLUMN revisado_em timestamptz, ADD COLUMN revisado_por_id bigint REFERENCES usuarios(id)");
            DB::statement("CREATE INDEX {$tabela}_revisado_por_id_idx ON {$tabela} (revisado_por_id)");
            DB::statement("ALTER TABLE {$tabela} ADD CONSTRAINT {$tabela}_revisado_completo
                CHECK ((revisado_em IS NULL) = (revisado_por_id IS NULL))");
            DB::statement("ALTER TABLE {$tabela} ADD CONSTRAINT {$tabela}_revisado_so_revisao_ou_concluida
                CHECK (revisado_em IS NULL OR status IN ('revisao_interna', 'concluida'))");
        }
        DB::statement(self::VIEW);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW v_registros_situacao');
        foreach (['registros', 'solicitacoes'] as $tabela) {
            DB::statement("ALTER TABLE {$tabela} DROP COLUMN revisado_por_id, DROP COLUMN revisado_em");
        }
        DB::statement(self::VIEW);
    }
};
