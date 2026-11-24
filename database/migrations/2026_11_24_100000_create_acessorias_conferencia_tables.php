<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Conferência de entregas com o Acessórias (docs/regras-negocio.md §6c).
 *
 * Fotografia SOMENTE LEITURA do que está no Acessórias para folha, fgts e inss. Nada aqui altera
 * registros/historico. Sem trigger de competência fechada (não são registros do DP) e sem GRANT ao n8n.
 * LGPD: não guarda comentários do Acessórias nem o token de acesso.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Uma linha por execução da sincronização (agendada ou manual).
        DB::statement(<<<'SQL'
            CREATE TABLE acessorias_sincronizacoes (
                id                   bigserial PRIMARY KEY,
                competencia          date NOT NULL,
                origem               varchar(10) NOT NULL,
                disparada_por        bigint REFERENCES usuarios(id),
                iniciada_em          timestamptz NOT NULL DEFAULT now(),
                concluida_em         timestamptz,
                situacao             varchar(15) NOT NULL DEFAULT 'em_andamento',
                empresas_consultadas integer NOT NULL DEFAULT 0,
                entregas_lidas       integer NOT NULL DEFAULT 0,
                erros                integer NOT NULL DEFAULT 0,
                mensagem_erro        text,
                CONSTRAINT acessorias_sincronizacoes_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
                CONSTRAINT acessorias_sincronizacoes_origem_check CHECK (origem IN ('agendada', 'manual')),
                CONSTRAINT acessorias_sincronizacoes_manual_check CHECK (origem <> 'manual' OR disparada_por IS NOT NULL),
                CONSTRAINT acessorias_sincronizacoes_situacao_check CHECK (situacao IN ('em_andamento', 'concluida', 'falhou')),
                CONSTRAINT acessorias_sincronizacoes_conclusao_check CHECK ((situacao = 'em_andamento') = (concluida_em IS NULL)),
                CONSTRAINT acessorias_sincronizacoes_periodo_check CHECK (concluida_em IS NULL OR concluida_em >= iniciada_em),
                CONSTRAINT acessorias_sincronizacoes_contadores_check CHECK (empresas_consultadas >= 0 AND entregas_lidas >= 0 AND erros >= 0)
            )
            SQL);
        DB::statement('CREATE INDEX acessorias_sincronizacoes_competencia_idx ON acessorias_sincronizacoes (competencia, iniciada_em DESC)');
        DB::statement('CREATE INDEX acessorias_sincronizacoes_disparada_por_idx ON acessorias_sincronizacoes (disparada_por)');
        DB::statement("CREATE UNIQUE INDEX acessorias_sincronizacoes_uma_em_andamento ON acessorias_sincronizacoes (competencia) WHERE situacao = 'em_andamento'");
        DB::statement("COMMENT ON TABLE acessorias_sincronizacoes IS 'Execuções da leitura do Acessórias (só leitura). No máximo uma em andamento por competência. mensagem_erro: só texto técnico, sem dados de cliente.'");

        // Resultado da consulta de cada empresa: distingue "sem entregas" de "erro" e de "não consultada" (sem linha).
        DB::statement(<<<'SQL'
            CREATE TABLE acessorias_consultas (
                id                bigserial PRIMARY KEY,
                competencia       date NOT NULL,
                empresa_id        bigint NOT NULL REFERENCES empresas(id),
                documento         varchar(14) NOT NULL,
                sincronizacao_id  bigint NOT NULL REFERENCES acessorias_sincronizacoes(id),
                consultado_em     timestamptz NOT NULL,
                resultado         varchar(10) NOT NULL,
                CONSTRAINT acessorias_consultas_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
                CONSTRAINT acessorias_consultas_documento_check CHECK (documento ~ '^([0-9]{11}|[0-9A-Z]{12}[0-9]{2})$'),
                CONSTRAINT acessorias_consultas_resultado_check CHECK (resultado IN ('ok', 'sem_dados', 'erro')),
                CONSTRAINT acessorias_consultas_unica UNIQUE (competencia, empresa_id)
            )
            SQL);
        DB::statement('CREATE INDEX acessorias_consultas_empresa_idx ON acessorias_consultas (empresa_id)');
        DB::statement('CREATE INDEX acessorias_consultas_sincronizacao_idx ON acessorias_consultas (sincronizacao_id)');
        DB::statement("COMMENT ON TABLE acessorias_consultas IS 'Última consulta ao Acessórias de cada empresa na competência (upsert por competencia, empresa_id). Sem linha = não consultada.'");

        // Fotografia mais recente das entregas mapeadas para folha/fgts/inss.
        DB::statement(<<<'SQL'
            CREATE TABLE acessorias_entregas (
                id                bigserial PRIMARY KEY,
                competencia       date NOT NULL,
                empresa_id        bigint NOT NULL REFERENCES empresas(id),
                servico_codigo    varchar(10) NOT NULL REFERENCES servicos(codigo),
                obrigacao         varchar(120) NOT NULL,
                status_acs        varchar(40) NOT NULL,
                prazo_tecnico     date,
                atraso_a_partir   date,
                enviado_em        date,
                finalizado_em     timestamptz,
                guia_lida         boolean NOT NULL DEFAULT false,
                sincronizacao_id  bigint NOT NULL REFERENCES acessorias_sincronizacoes(id),
                consultado_em     timestamptz NOT NULL,
                CONSTRAINT acessorias_entregas_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1)
            )
            SQL);
        DB::statement('CREATE INDEX acessorias_entregas_chave_idx ON acessorias_entregas (competencia, empresa_id, servico_codigo)');
        DB::statement('CREATE INDEX acessorias_entregas_competencia_servico_idx ON acessorias_entregas (competencia, servico_codigo)');
        DB::statement('CREATE INDEX acessorias_entregas_empresa_idx ON acessorias_entregas (empresa_id)');
        DB::statement('CREATE INDEX acessorias_entregas_servico_idx ON acessorias_entregas (servico_codigo)');
        DB::statement('CREATE INDEX acessorias_entregas_sincronizacao_idx ON acessorias_entregas (sincronizacao_id)');
        DB::statement("COMMENT ON TABLE acessorias_entregas IS 'Fotografia das entregas do Acessórias (só leitura). Sem UNIQUE por competência × empresa × serviço: mais de uma linha = verificar. A cada consulta as linhas da competência × empresa são substituídas (DELETE + INSERT na mesma transação). Não guarda comentários (LGPD).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.servico_codigo IS 'folha, fgts ou inss. GUIA DAE (doméstica) gera uma linha para fgts e outra para inss.'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.status_acs IS 'Texto cru do Acessórias (ex.: Ent. antecipada, Atrasada!).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.prazo_tecnico IS 'EntDtPrazo (informativo; o prazo de referência é o interno).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.atraso_a_partir IS 'EntDtAtraso (informativo).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.enviado_em IS 'EntDtEntrega; NULL quando 0000-00-00 (não enviado).'");
        DB::statement("COMMENT ON COLUMN acessorias_entregas.guia_lida IS 'EntGuiaLida preenchido (a API não informa a data da leitura).'");
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS acessorias_entregas');
        DB::statement('DROP TABLE IF EXISTS acessorias_consultas');
        DB::statement('DROP TABLE IF EXISTS acessorias_sincronizacoes');
    }
};
