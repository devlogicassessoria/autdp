<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 3 — solicitações por demanda:
 * - dp.solicitacao_modelo_etapas: checklist de cada tipo (copiado para a solicitação na criação);
 * - dp.solicitacao_etapas.indica_entrega: etapa de entrega ao cliente (regra de conclusão, decisão 23/11/2026);
 * - CHECKs de datas: documentação completa e conclusão não antes do recebimento.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE dp.solicitacao_modelo_etapas (
                tipo            dp.tipo_solicitacao NOT NULL,
                ordem           smallint NOT NULL,
                descricao       varchar(120) NOT NULL,
                indica_entrega  boolean NOT NULL DEFAULT false,
                PRIMARY KEY (tipo, ordem)
            )
            SQL);
        DB::statement('ALTER TABLE dp.solicitacao_etapas ADD COLUMN indica_entrega boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE dp.solicitacoes ADD CONSTRAINT solicitacoes_documentacao_apos_recebimento
            CHECK (documentacao_completa_em IS NULL OR documentacao_completa_em >= recebida_em)');
        DB::statement('ALTER TABLE dp.solicitacoes ADD CONSTRAINT solicitacoes_conclusao_apos_recebimento
            CHECK (concluida_em IS NULL OR concluida_em >= recebida_em)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE dp.solicitacoes DROP CONSTRAINT IF EXISTS solicitacoes_conclusao_apos_recebimento');
        DB::statement('ALTER TABLE dp.solicitacoes DROP CONSTRAINT IF EXISTS solicitacoes_documentacao_apos_recebimento');
        DB::statement('ALTER TABLE dp.solicitacao_etapas DROP COLUMN IF EXISTS indica_entrega');
        DB::statement('DROP TABLE IF EXISTS dp.solicitacao_modelo_etapas');
    }
};
