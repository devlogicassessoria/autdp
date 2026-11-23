-- Logic DP — modelo de dados de referência (PostgreSQL 16)
-- As migrations Laravel são a forma executável; mantenha este arquivo em sincronia.

CREATE SCHEMA IF NOT EXISTS dp;
CREATE SCHEMA IF NOT EXISTS integracao;

-- ---------------------------------------------------------------- tipos
CREATE TYPE dp.tipo_folha       AS ENUM ('variavel', 'fixa', 'domestica', 'prolabore', 'sem_folha');
CREATE TYPE dp.papel_usuario    AS ENUM ('gerente', 'colaborador', 'visualizador');
CREATE TYPE dp.status_atividade AS ENUM ('pendente', 'aguardando_documentacao', 'em_andamento', 'concluida', 'suspensa', 'nao_aplicavel');
CREATE TYPE dp.status_competencia AS ENUM ('aberta', 'fechada');
CREATE TYPE dp.tipo_solicitacao AS ENUM ('admissao', 'ferias', 'rescisao', 'decimo_terceiro', 'afastamento', 'rubricas', 'outra');

-- ---------------------------------------------------------------- pessoas
-- Autenticação do Laravel usa esta tabela (não existe public.users).
-- Tabelas de infraestrutura do Laravel (sessions, cache, jobs, migrations) ficam em public.
CREATE TABLE dp.usuarios (
    id            bigserial PRIMARY KEY,
    nome          varchar(120) NOT NULL,
    email         varchar(180) NOT NULL UNIQUE,
    papel         dp.papel_usuario NOT NULL DEFAULT 'colaborador',
    analista      boolean NOT NULL DEFAULT true,       -- aparece nas listas de responsável
    ativo         boolean NOT NULL DEFAULT true,
    password      varchar(255) NOT NULL,
    remember_token varchar(100),
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------- cadastro
CREATE TABLE dp.empresas (
    id                  bigserial PRIMARY KEY,
    codigo              varchar(20) NOT NULL UNIQUE,   -- código Domínio; domésticas usam D01..Dnn
    codigo_dominio      boolean NOT NULL DEFAULT true, -- false para domésticas (processo no eSocial)
    razao_social        varchar(200) NOT NULL,
    documento           varchar(14),                   -- CNPJ ou CPF, só dígitos
    grupo               varchar(80),
    qtd_funcionarios    integer,
    tipo_folha          dp.tipo_folha NOT NULL,
    analista_id         bigint REFERENCES dp.usuarios(id),
    resp_rescisao_id    bigint REFERENCES dp.usuarios(id),
    terceirizado        varchar(80),
    canal_recebimento   varchar(60),                   -- Onvio, Digisac, e-mail
    canal_envio         varchar(60),                   -- Onvio/Acessórias, Digisac
    observacao_fixa     text,
    revisar             text,                          -- motivo; vazio = conferido
    inicio_competencia  date NOT NULL,                 -- 1º dia do mês
    saida_competencia   date,
    ativo               boolean NOT NULL DEFAULT true,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    CHECK (extract(day FROM inicio_competencia) = 1),
    CHECK (saida_competencia IS NULL OR extract(day FROM saida_competencia) = 1),
    CHECK (saida_competencia IS NULL OR saida_competencia >= inicio_competencia)
);
CREATE INDEX ON dp.empresas (analista_id);
CREATE INDEX ON dp.empresas (resp_rescisao_id);
CREATE INDEX ON dp.empresas (tipo_folha) WHERE ativo;

-- ---------------------------------------------------------------- catálogo de serviços
CREATE TABLE dp.servicos (
    codigo           varchar(10) PRIMARY KEY,           -- folha, fgts, inss, dctf, d13a, f13a, d13b, i13b, f13b
    nome             varchar(120) NOT NULL,
    nome_curto       varchar(30) NOT NULL,
    mes_competencia  smallint CHECK (mes_competencia BETWEEN 1 AND 12), -- null = mensal
    regra_prazo      jsonb NOT NULL,                    -- interpretada por App\Domain\Prazos
    ordem            smallint NOT NULL,
    tipos_aplicaveis dp.tipo_folha[] NOT NULL
);

CREATE TABLE dp.servico_etapas (
    id              bigserial PRIMARY KEY,
    servico_codigo  varchar(10) NOT NULL REFERENCES dp.servicos(codigo),
    tipo_folha      dp.tipo_folha,                      -- null = vale para todos; senão, específica
    ordem           smallint NOT NULL,
    descricao       varchar(120) NOT NULL,
    indica_entrega  boolean NOT NULL DEFAULT false,     -- "Enviada ao cliente" / "Transmitida"
    UNIQUE NULLS NOT DISTINCT (servico_codigo, tipo_folha, ordem)   -- etapas gerais (tipo nulo) também únicas
);

CREATE TABLE dp.empresa_servico_excecoes (
    empresa_id      bigint NOT NULL REFERENCES dp.empresas(id),
    servico_codigo  varchar(10) NOT NULL REFERENCES dp.servicos(codigo),
    motivo          text,
    PRIMARY KEY (empresa_id, servico_codigo)
);
CREATE INDEX ON dp.empresa_servico_excecoes (servico_codigo);

CREATE TABLE dp.feriados (
    data         date PRIMARY KEY,
    descricao    varchar(80) NOT NULL,
    abrangencia  varchar(20) NOT NULL DEFAULT 'nacional'  -- nacional, estadual, municipal, ponto_facultativo
);

-- ---------------------------------------------------------------- competências e registros
CREATE TABLE dp.competencias (
    id           bigserial PRIMARY KEY,
    referencia   date NOT NULL UNIQUE CHECK (extract(day FROM referencia) = 1),
    status       dp.status_competencia NOT NULL DEFAULT 'aberta',
    aberta_em    timestamptz NOT NULL DEFAULT now(),
    aberta_por   bigint REFERENCES dp.usuarios(id),
    fechada_em   timestamptz,
    fechada_por  bigint REFERENCES dp.usuarios(id),
    CHECK ((status = 'fechada') = (fechada_em IS NOT NULL AND fechada_por IS NOT NULL))
);
CREATE INDEX ON dp.competencias (aberta_por);
CREATE INDEX ON dp.competencias (fechada_por);

-- Um registro por empresa × serviço × competência.
CREATE TABLE dp.registros (
    id                   bigserial PRIMARY KEY,
    competencia_id       bigint NOT NULL REFERENCES dp.competencias(id),
    empresa_id           bigint NOT NULL REFERENCES dp.empresas(id),
    servico_codigo       varchar(10) NOT NULL REFERENCES dp.servicos(codigo),
    status               dp.status_atividade NOT NULL DEFAULT 'pendente',
    prazo_base           date,                          -- data pela regra, antes do ajuste de dia útil
    prazo                date,                          -- data efetiva (próximo dia útil)
    responsavel_id       bigint REFERENCES dp.usuarios(id),
    data_inicio          date,
    data_conclusao       date,
    entrega_confirmada   boolean NOT NULL DEFAULT false,
    pendencias           text,
    observacoes          text,
    atualizado_por       bigint REFERENCES dp.usuarios(id),
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    tipo_folha           dp.tipo_folha NOT NULL,             -- da empresa na abertura (congela prazo e etapas)
    UNIQUE (competencia_id, empresa_id, servico_codigo),
    CHECK (status <> 'concluida' OR (entrega_confirmada AND data_conclusao IS NOT NULL)),
    CHECK (status <> 'aguardando_documentacao' OR coalesce(trim(pendencias), '') <> '')
);
CREATE INDEX ON dp.registros (competencia_id, servico_codigo, status);
CREATE INDEX ON dp.registros (responsavel_id) WHERE status NOT IN ('concluida', 'nao_aplicavel', 'suspensa');
CREATE INDEX ON dp.registros (prazo) WHERE status NOT IN ('concluida', 'nao_aplicavel', 'suspensa');
CREATE INDEX ON dp.registros (empresa_id);
CREATE INDEX ON dp.registros (servico_codigo);
CREATE INDEX ON dp.registros (atualizado_por);

CREATE TABLE dp.registro_etapas (
    registro_id   bigint NOT NULL REFERENCES dp.registros(id) ON DELETE CASCADE,
    etapa_id      bigint NOT NULL REFERENCES dp.servico_etapas(id),
    concluida     boolean NOT NULL DEFAULT false,
    concluida_em  timestamptz,
    concluida_por bigint REFERENCES dp.usuarios(id),
    PRIMARY KEY (registro_id, etapa_id)
);
CREATE INDEX ON dp.registro_etapas (etapa_id);
CREATE INDEX ON dp.registro_etapas (concluida_por);

-- Competência fechada é somente leitura: o banco recusa escrita em registros/etapas dela.
CREATE OR REPLACE FUNCTION dp.bloquear_competencia_fechada() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_competencias bigint[];
    v_fechada boolean;
BEGIN
    IF TG_TABLE_NAME = 'registros' THEN
        IF TG_OP = 'INSERT' THEN
            v_competencias := ARRAY[NEW.competencia_id];
        ELSIF TG_OP = 'UPDATE' THEN
            v_competencias := ARRAY[OLD.competencia_id, NEW.competencia_id];
        ELSE
            v_competencias := ARRAY[OLD.competencia_id];
        END IF;
    ELSE
        SELECT array_agg(r.competencia_id) INTO v_competencias
        FROM dp.registros r
        WHERE r.id IN (
            CASE WHEN TG_OP = 'DELETE' THEN OLD.registro_id ELSE NEW.registro_id END,
            CASE WHEN TG_OP = 'UPDATE' THEN OLD.registro_id ELSE NULL END
        );
    END IF;

    -- Trava a linha da competência (FOR SHARE) SEM filtrar por status: assim a escrita espera
    -- um fechamento em andamento (FOR UPDATE) e, depois dele, lê o status já confirmado.
    -- Filtrar por status antes de travar avaliaria a versão antiga ('aberta') e não esperaria.
    SELECT coalesce(bool_or(t.status = 'fechada'), false) INTO v_fechada
    FROM (SELECT c.status FROM dp.competencias c WHERE c.id = ANY (v_competencias) FOR SHARE) t;

    IF v_fechada THEN
        RAISE EXCEPTION 'Competência fechada: somente leitura. Só a gerência pode reabrir.'
            USING ERRCODE = 'check_violation', HINT = 'dp.bloquear_competencia_fechada';
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;
    RETURN NEW;
END $$;

CREATE TRIGGER registros_bloquear_competencia_fechada
    BEFORE INSERT OR UPDATE OR DELETE ON dp.registros
    FOR EACH ROW EXECUTE FUNCTION dp.bloquear_competencia_fechada();

CREATE TRIGGER registro_etapas_bloquear_competencia_fechada
    BEFORE INSERT OR UPDATE OR DELETE ON dp.registro_etapas
    FOR EACH ROW EXECUTE FUNCTION dp.bloquear_competencia_fechada();

-- ---------------------------------------------------------------- solicitações por demanda
CREATE TABLE dp.solicitacoes (
    id                         bigserial PRIMARY KEY,
    tipo                       dp.tipo_solicitacao NOT NULL,
    empresa_id                 bigint REFERENCES dp.empresas(id),   -- null enquanto "cliente a confirmar"
    funcionario_nome           varchar(150),
    titulo                     varchar(250),
    canal                      varchar(40) NOT NULL,                -- onvio, email, digisac, outro
    recebida_em                date NOT NULL,
    documentacao_completa      boolean NOT NULL DEFAULT true,
    documentacao_completa_em   date,
    documentacao_pendente      text,
    prazo                      date,                                -- null enquanto documentação incompleta
    responsavel_id             bigint REFERENCES dp.usuarios(id),
    status                     dp.status_atividade NOT NULL DEFAULT 'pendente',
    entrega_confirmada         boolean NOT NULL DEFAULT false,
    concluida_em               date,
    onvio_id                   varchar(40) UNIQUE,                  -- vínculo com integracao.onvio_solicitacoes
    observacoes                text,
    criada_por                 bigint REFERENCES dp.usuarios(id),
    created_at                 timestamptz NOT NULL DEFAULT now(),
    updated_at                 timestamptz NOT NULL DEFAULT now(),
    CHECK (status <> 'concluida' OR (entrega_confirmada AND concluida_em IS NOT NULL)),
    CHECK (status <> 'aguardando_documentacao' OR coalesce(trim(documentacao_pendente), '') <> ''),
    CHECK (documentacao_completa OR documentacao_completa_em IS NOT NULL OR prazo IS NULL),  -- incompleta = sem prazo
    CONSTRAINT solicitacoes_documentacao_apos_recebimento CHECK (documentacao_completa_em IS NULL OR documentacao_completa_em >= recebida_em),
    CONSTRAINT solicitacoes_conclusao_apos_recebimento CHECK (concluida_em IS NULL OR concluida_em >= recebida_em),
    CONSTRAINT solicitacoes_sem_nao_aplicavel CHECK (status <> 'nao_aplicavel'),
    CONSTRAINT solicitacoes_conclusao_so_concluida CHECK (concluida_em IS NULL OR status = 'concluida'),
    CONSTRAINT solicitacoes_completa_sem_data CHECK (NOT (documentacao_completa AND documentacao_completa_em IS NOT NULL)),
    CONSTRAINT solicitacoes_concluida_documentacao_completa CHECK (status <> 'concluida' OR documentacao_completa OR documentacao_completa_em IS NOT NULL)
);
CREATE INDEX ON dp.solicitacoes (status, prazo);
CREATE INDEX ON dp.solicitacoes (empresa_id);
CREATE INDEX ON dp.solicitacoes (responsavel_id);
CREATE INDEX ON dp.solicitacoes (criada_por);

CREATE TABLE dp.solicitacao_etapas (
    solicitacao_id bigint NOT NULL REFERENCES dp.solicitacoes(id) ON DELETE CASCADE,
    ordem          smallint NOT NULL,
    descricao      varchar(120) NOT NULL,
    concluida      boolean NOT NULL DEFAULT false,
    concluida_em   timestamptz,
    concluida_por  bigint REFERENCES dp.usuarios(id),
    indica_entrega boolean NOT NULL DEFAULT false,   -- etapa de entrega ao cliente (copiada do modelo)
    PRIMARY KEY (solicitacao_id, ordem)
);
CREATE INDEX ON dp.solicitacao_etapas (concluida_por);

-- Checklist de cada tipo de solicitação, copiado para dp.solicitacao_etapas na criação.
CREATE TABLE dp.solicitacao_modelo_etapas (
    tipo            dp.tipo_solicitacao NOT NULL,
    ordem           smallint NOT NULL,
    descricao       varchar(120) NOT NULL,
    indica_entrega  boolean NOT NULL DEFAULT false,
    PRIMARY KEY (tipo, ordem)
);

-- ---------------------------------------------------------------- auditoria
CREATE TABLE dp.historico (
    id              bigserial PRIMARY KEY,
    entidade        varchar(40) NOT NULL,    -- registro, solicitacao, empresa, competencia, feriado
    entidade_id     bigint NOT NULL,
    acao            varchar(40) NOT NULL,    -- status, responsavel, etapa, cadastro, abertura, fechamento...
    valor_anterior  jsonb,
    valor_novo      jsonb,
    usuario_id      bigint REFERENCES dp.usuarios(id),
    ocorrido_em     timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON dp.historico (entidade, entidade_id, ocorrido_em DESC);
CREATE INDEX ON dp.historico (usuario_id);

-- ---------------------------------------------------------------- integração Onvio (escrita pelo n8n)
CREATE TABLE integracao.onvio_solicitacoes (
    onvio_id          varchar(40) PRIMARY KEY,
    tipo              varchar(60) NOT NULL,     -- Férias, Rescisão, Admissão / Cadastro, Afastamento...
    subtipo           varchar(80),
    titulo            varchar(250),
    cliente_onvio     varchar(200),
    cod_cliente       varchar(80),              -- código único ou candidatos separados por "|"
    cliente_ok        boolean NOT NULL DEFAULT false,
    responsavel       varchar(80),
    status            varchar(40) NOT NULL,     -- Aguardando escritório, Nova movimentação, Concluída, Verificar
    ultimo_evento     varchar(20) NOT NULL,     -- cadastrada, tramite, concluida, outro
    ultimo_evento_em  timestamptz NOT NULL,
    aberta_em         timestamptz,
    link              text NOT NULL,
    lida              boolean NOT NULL DEFAULT false,
    lida_por          bigint,                   -- preenchido pelo sistema DP
    lida_em           timestamptz,
    updated_at        timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE integracao.onvio_eventos (
    id             bigserial PRIMARY KEY,
    onvio_id       varchar(40) NOT NULL,
    evento         varchar(20) NOT NULL,
    tipo           varchar(60),
    subtipo        varchar(80),
    titulo         varchar(250),
    cliente_onvio  varchar(200),
    cod_cliente    varchar(80),
    recebido_em    timestamptz NOT NULL,
    assunto        varchar(250),
    message_id     varchar(250) UNIQUE          -- evita duplicar o mesmo e-mail
);
CREATE INDEX ON integracao.onvio_eventos (onvio_id, recebido_em DESC);

-- ---------------------------------------------------------------- visões
-- Situação efetiva (inclui "em_atraso" calculado). Status finais nunca ficam em atraso.
CREATE VIEW dp.v_registros_situacao AS
SELECT r.*,
       CASE WHEN r.status IN ('concluida', 'nao_aplicavel', 'suspensa') THEN r.status::text
            WHEN r.prazo IS NOT NULL AND r.prazo < current_date THEN 'em_atraso'
            ELSE r.status::text END AS situacao
FROM dp.registros r;

CREATE VIEW dp.v_pendencias_onvio AS
SELECT s.*, e.id AS empresa_id
FROM integracao.onvio_solicitacoes s
LEFT JOIN dp.empresas e ON s.cliente_ok AND e.codigo = s.cod_cliente
WHERE s.status <> 'Concluída';

-- ---------------------------------------------------------------- acesso do n8n
-- CREATE ROLE n8n_writer LOGIN PASSWORD '...';  -- senha só no .env do servidor
-- GRANT USAGE ON SCHEMA integracao TO n8n_writer;
-- GRANT SELECT, INSERT, UPDATE ON integracao.onvio_solicitacoes, integracao.onvio_eventos TO n8n_writer;
-- GRANT USAGE ON SEQUENCE integracao.onvio_eventos_id_seq TO n8n_writer;
-- GRANT USAGE ON SCHEMA dp TO n8n_writer; GRANT SELECT (codigo, razao_social, analista_id, resp_rescisao_id) ON dp.empresas TO n8n_writer;
