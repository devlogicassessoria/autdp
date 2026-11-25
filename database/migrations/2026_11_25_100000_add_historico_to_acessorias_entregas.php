<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Visualização e linha do tempo das entregas do Acessórias (docs/regras-negocio.md §6c, decisão de 25/11/2026).
 *
 * - acessorias_entregas ganha EntID, quem entregou no escritório e o resumo do histórico (envio e visualizações);
 * - acessorias_entrega_eventos: linha do tempo normalizada, substituída junto com a fotografia da empresa;
 * - acessorias_leituras: acompanhamento PERSISTENTE de "não lida" → "lida" (não é apagada na substituição).
 * LGPD: só datas, situação, canal e "tem anexo". Nunca nome, e-mail, telefone, IP, nome de arquivo ou texto do histórico.
 * Continua só leitura do Acessórias e sem tocar em registros/historico.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE acessorias_entregas
                ADD COLUMN ent_id                   bigint,
                ADD COLUMN responsavel_entrega      varchar(120),
                ADD COLUMN enviada_em               timestamptz,
                ADD COLUMN canal_envio              varchar(20),
                ADD COLUMN primeira_visualizacao_em timestamptz,
                ADD COLUMN ultima_visualizacao_em   timestamptz,
                ADD COLUMN visualizacoes            integer NOT NULL DEFAULT 0,
                ADD CONSTRAINT acessorias_entregas_ent_id_check CHECK (ent_id IS NULL OR ent_id > 0),
                ADD CONSTRAINT acessorias_entregas_canal_envio_check
                    CHECK (canal_envio IS NULL OR (canal_envio IN ('agendamento', 'email', 'whatsapp', 'email_whatsapp') AND enviada_em IS NOT NULL)),
                ADD CONSTRAINT acessorias_entregas_visualizacoes_check CHECK (
                    visualizacoes >= 0
                    AND (visualizacoes = 0) = (primeira_visualizacao_em IS NULL)
                    AND (primeira_visualizacao_em IS NULL) = (ultima_visualizacao_em IS NULL)
                    AND (ultima_visualizacao_em IS NULL OR ultima_visualizacao_em >= primeira_visualizacao_em)
                )
            SQL);
        DB::statement('CREATE INDEX acessorias_entregas_ent_id_idx ON acessorias_entregas (competencia, empresa_id, ent_id)');
        DB::statement("COMMENT ON COLUMN acessorias_entregas.ent_id IS 'Config.EntID: id único e estável da entrega no Acessórias. GUIA DAE (fgts + inss) tem o mesmo ent_id nas duas linhas.'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.responsavel_entrega IS 'Funcionário do ESCRITÓRIO que fez a entrega (RespEntrega). Nunca dado do cliente.'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.enviada_em IS 'Último envio da guia segundo o histórico (linha \"Guia enviada\"). Pode diferir de enviado_em (EntDtEntrega).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.canal_envio IS 'Canal do último envio: agendamento, email, whatsapp, email_whatsapp; NULL se o histórico não diz.'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.primeira_visualizacao_em IS '1ª linha \"acessou o arquivo\" do histórico (só registrada no acesso pelo link do e-mail).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.ultima_visualizacao_em IS 'Última linha \"acessou o arquivo\" do histórico.'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.visualizacoes IS 'Quantidade de linhas \"acessou o arquivo\" no histórico. 0 com guia_lida = aberta por outro meio (data não registrada).'");

        DB::statement(<<<'SQL'
            CREATE TABLE acessorias_entrega_eventos (
                id                bigserial PRIMARY KEY,
                competencia       date NOT NULL,
                empresa_id        bigint NOT NULL REFERENCES empresas(id),
                ent_id            bigint NOT NULL,
                ocorrido_em       timestamptz NOT NULL,
                tipo              varchar(15) NOT NULL,
                status_de         varchar(40),
                status_para       varchar(40),
                canal             varchar(20),
                com_anexo         boolean,
                sincronizacao_id  bigint NOT NULL REFERENCES acessorias_sincronizacoes(id),
                CONSTRAINT acessorias_entrega_eventos_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
                CONSTRAINT acessorias_entrega_eventos_ent_id_check CHECK (ent_id > 0),
                CONSTRAINT acessorias_entrega_eventos_tipo_check CHECK (tipo IN ('status', 'envio', 'visualizacao', 'anexo', 'outro')),
                CONSTRAINT acessorias_entrega_eventos_status_check CHECK (tipo = 'status' OR (status_de IS NULL AND status_para IS NULL)),
                CONSTRAINT acessorias_entrega_eventos_canal_check CHECK (
                    canal IS NULL
                    OR (tipo = 'envio' AND canal IN ('agendamento', 'email', 'whatsapp', 'email_whatsapp'))
                    OR (tipo = 'visualizacao' AND canal = 'link_email')
                ),
                CONSTRAINT acessorias_entrega_eventos_anexo_check CHECK (
                    (tipo IN ('status', 'anexo')) = (com_anexo IS NOT NULL) AND (tipo <> 'anexo' OR com_anexo)
                )
            )
            SQL);
        DB::statement('CREATE INDEX acessorias_entrega_eventos_chave_idx ON acessorias_entrega_eventos (competencia, empresa_id, ent_id, ocorrido_em)');
        DB::statement('CREATE INDEX acessorias_entrega_eventos_empresa_idx ON acessorias_entrega_eventos (empresa_id)');
        DB::statement('CREATE INDEX acessorias_entrega_eventos_sincronizacao_idx ON acessorias_entrega_eventos (sincronizacao_id)');
        DB::statement("COMMENT ON TABLE acessorias_entrega_eventos IS 'Linha do tempo de cada entrega do Acessórias, interpretada do histórico (só leitura). Substituída junto com a fotografia da competência × empresa. LGPD: sem nome, e-mail, telefone, IP, arquivo ou texto livre.'");
        DB::statement("COMMENT ON COLUMN acessorias_entrega_eventos.tipo IS 'status (mudança de situação), envio (guia enviada), visualizacao (acessou o arquivo), anexo, outro (linha não reconhecida, só a data).'");
        DB::statement("COMMENT ON COLUMN acessorias_entrega_eventos.com_anexo IS 'Só em status/anexo: o registro trouxe anexo. NULL nos demais tipos.'");

        DB::statement(<<<'SQL'
            CREATE TABLE acessorias_leituras (
                id                               bigserial PRIMARY KEY,
                competencia                      date NOT NULL,
                empresa_id                       bigint NOT NULL REFERENCES empresas(id),
                ent_id                           bigint NOT NULL,
                nao_lida_visto_em                timestamptz,
                lida_detectada_em                timestamptz,
                lida_no_primeiro_acompanhamento  boolean NOT NULL DEFAULT false,
                criado_em                        timestamptz NOT NULL DEFAULT now(),
                atualizado_em                    timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT acessorias_leituras_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
                CONSTRAINT acessorias_leituras_ent_id_check CHECK (ent_id > 0),
                CONSTRAINT acessorias_leituras_algum_check CHECK (nao_lida_visto_em IS NOT NULL OR lida_detectada_em IS NOT NULL),
                CONSTRAINT acessorias_leituras_ordem_check CHECK (nao_lida_visto_em IS NULL OR lida_detectada_em IS NULL OR nao_lida_visto_em <= lida_detectada_em),
                CONSTRAINT acessorias_leituras_primeiro_check CHECK (
                    NOT lida_no_primeiro_acompanhamento OR (lida_detectada_em IS NOT NULL AND nao_lida_visto_em IS NULL)
                ),
                CONSTRAINT acessorias_leituras_unica UNIQUE (competencia, empresa_id, ent_id)
            )
            SQL);
        DB::statement('CREATE INDEX acessorias_leituras_empresa_idx ON acessorias_leituras (empresa_id)');
        DB::statement("COMMENT ON TABLE acessorias_leituras IS 'Acompanhamento persistente da leitura da guia (visualização detectada pelo sistema, §6c). NÃO é apagada quando a fotografia é substituída. Único por competência × empresa × ent_id (documento repetido entre empresas = mesmo ent_id).'");
        DB::statement("COMMENT ON COLUMN acessorias_leituras.nao_lida_visto_em IS 'Última sincronização em que a guia estava não lida (deixa de mudar depois que foi lida).'");
        DB::statement("COMMENT ON COLUMN acessorias_leituras.lida_detectada_em IS 'Primeira sincronização em que a guia apareceu lida. A leitura aconteceu entre nao_lida_visto_em e este instante.'");
        DB::statement("COMMENT ON COLUMN acessorias_leituras.lida_no_primeiro_acompanhamento IS 'A guia já estava lida na primeira consulta: lida antes do acompanhamento.'");
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS acessorias_leituras');
        DB::statement('DROP TABLE IF EXISTS acessorias_entrega_eventos');
        DB::statement('DROP INDEX IF EXISTS acessorias_entregas_ent_id_idx');
        DB::statement(<<<'SQL'
            ALTER TABLE acessorias_entregas
                DROP CONSTRAINT IF EXISTS acessorias_entregas_visualizacoes_check,
                DROP CONSTRAINT IF EXISTS acessorias_entregas_canal_envio_check,
                DROP CONSTRAINT IF EXISTS acessorias_entregas_ent_id_check,
                DROP COLUMN IF EXISTS visualizacoes,
                DROP COLUMN IF EXISTS ultima_visualizacao_em,
                DROP COLUMN IF EXISTS primeira_visualizacao_em,
                DROP COLUMN IF EXISTS canal_envio,
                DROP COLUMN IF EXISTS enviada_em,
                DROP COLUMN IF EXISTS responsavel_entrega,
                DROP COLUMN IF EXISTS ent_id
            SQL);
    }
};
