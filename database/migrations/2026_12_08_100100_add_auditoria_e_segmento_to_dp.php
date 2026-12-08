<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Auditoria (decisão de 08/12/2026, regras §3 "Auditoria" e §6b):
 * - empresas.auditor_id: auditor da empresa (um por empresa, escolhido pela gerência). Com auditor, atividades e
 *   solicitações da empresa só concluem a partir da revisão interna com "Revisado" e "Auditado";
 * - empresas.segmento: atividade da empresa (ex.: "Produtor rural"), separada do grupo de empresas;
 * - registros/solicitacoes.auditado_em e auditado_por_id: check "Auditado". Andam juntos, só em revisão interna ou
 *   concluída (como o "Revisado") e nunca sem "Revisado".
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
        DB::statement('ALTER TABLE empresas ADD COLUMN segmento varchar(60), ADD COLUMN auditor_id bigint REFERENCES usuarios(id)');
        DB::statement('CREATE INDEX empresas_auditor_id_idx ON empresas (auditor_id)');

        DB::statement('DROP VIEW v_registros_situacao');
        foreach (['registros', 'solicitacoes'] as $tabela) {
            DB::statement("ALTER TABLE {$tabela} ADD COLUMN auditado_em timestamptz, ADD COLUMN auditado_por_id bigint REFERENCES usuarios(id)");
            DB::statement("CREATE INDEX {$tabela}_auditado_por_id_idx ON {$tabela} (auditado_por_id)");
            DB::statement("ALTER TABLE {$tabela} ADD CONSTRAINT {$tabela}_auditado_completo
                CHECK ((auditado_em IS NULL) = (auditado_por_id IS NULL))");
            DB::statement("ALTER TABLE {$tabela} ADD CONSTRAINT {$tabela}_auditado_so_revisao_ou_concluida
                CHECK (auditado_em IS NULL OR status IN ('revisao_interna', 'concluida'))");
            DB::statement("ALTER TABLE {$tabela} ADD CONSTRAINT {$tabela}_auditado_exige_revisado
                CHECK (auditado_em IS NULL OR revisado_em IS NOT NULL)");
        }
        DB::statement(self::VIEW);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW v_registros_situacao');
        foreach (['registros', 'solicitacoes'] as $tabela) {
            DB::statement("ALTER TABLE {$tabela} DROP COLUMN auditado_por_id, DROP COLUMN auditado_em");
        }
        DB::statement(self::VIEW);
        DB::statement('ALTER TABLE empresas DROP COLUMN auditor_id, DROP COLUMN segmento');
    }
};
