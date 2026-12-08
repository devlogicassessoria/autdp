-- Logic DP — modelo de dados de referência (PostgreSQL 16+)
-- As migrations Laravel são a forma executável; mantenha este arquivo em sincronia.
-- Tudo fica num único schema (DB_SCHEMA: logic_dp; testes: logic_dp_test), num banco que pode ser
-- compartilhado com outros projetos (projetosdev). Para carregar manualmente:
--   CREATE SCHEMA logic_dp; SET search_path = logic_dp;  e então este arquivo.

-- ---------------------------------------------------------------- tipos
CREATE TYPE tipo_folha       AS ENUM ('variavel', 'fixa', 'domestica', 'prolabore', 'sem_folha');
CREATE TYPE papel_usuario    AS ENUM ('gerente', 'colaborador', 'auditor', 'visualizador');
-- auditor: 08/12/2026 (migration 2026_12_08_100000; ADD VALUE IF NOT EXISTS 'auditor' AFTER 'colaborador', fora de transação).
CREATE TYPE status_atividade AS ENUM ('pendente', 'aguardando_documentacao', 'em_andamento', 'revisao_interna', 'concluida', 'suspensa', 'nao_aplicavel');
-- revisao_interna: 30/11/2026 (migration 2026_11_30_100000; ALTER TYPE ... ADD VALUE IF NOT EXISTS 'revisao_interna' BEFORE 'concluida', fora de transação). Não é status final.
CREATE TYPE status_competencia AS ENUM ('aberta', 'fechada');
CREATE TYPE tipo_solicitacao AS ENUM ('admissao', 'ferias', 'rescisao', 'decimo_terceiro', 'afastamento', 'rubricas', 'outra');

-- ---------------------------------------------------------------- pessoas
-- Autenticação do Laravel usa esta tabela (não existe users).
-- Tabelas de infraestrutura do Laravel (sessions, cache, jobs, migrations) ficam em public.
CREATE TABLE usuarios (
    id            bigserial PRIMARY KEY,
    nome          varchar(120) NOT NULL,
    email         varchar(180) NOT NULL UNIQUE,
    papel         papel_usuario NOT NULL DEFAULT 'colaborador',
    analista      boolean NOT NULL DEFAULT true,       -- aparece nas listas de responsável
    ativo         boolean NOT NULL DEFAULT true,
    password      varchar(255) NOT NULL,
    remember_token varchar(100),
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    deve_trocar_senha boolean NOT NULL DEFAULT false,  -- senha provisória: troca obrigatória no próximo acesso
    onvio_visto_em timestamptz                         -- sino do Onvio: avisos com evento até aqui já vistos; null = começa no 1º acesso
);

-- ---------------------------------------------------------------- cadastro
CREATE TABLE empresas (
    id                  bigserial PRIMARY KEY,
    codigo              varchar(20) NOT NULL UNIQUE,   -- código Domínio; domésticas usam D01..Dnn
    codigo_dominio      boolean NOT NULL DEFAULT true, -- false para domésticas (processo no eSocial)
    razao_social        varchar(200) NOT NULL,
    documento           varchar(14),                   -- CNPJ ou CPF, só dígitos
    grupo               varchar(80),
    qtd_funcionarios    integer,
    tipo_folha          tipo_folha NOT NULL,
    analista_id         bigint REFERENCES usuarios(id),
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
    segmento            varchar(60),                   -- atividade (ex.: Produtor rural); separado do grupo (08/12/2026)
    auditor_id          bigint REFERENCES usuarios(id), -- auditoria obrigatória quando preenchido (08/12/2026)
    CHECK (extract(day FROM inicio_competencia) = 1),
    CHECK (saida_competencia IS NULL OR extract(day FROM saida_competencia) = 1),
    CHECK (saida_competencia IS NULL OR saida_competencia >= inicio_competencia)
);
CREATE INDEX ON empresas (analista_id);
CREATE INDEX empresas_auditor_id_idx ON empresas (auditor_id);
CREATE INDEX ON empresas (tipo_folha) WHERE ativo;

-- ---------------------------------------------------------------- catálogo de serviços
CREATE TABLE servicos (
    codigo           varchar(10) PRIMARY KEY,           -- folha, fgts, inss, dctf, d13a, f13a, d13b, i13b, f13b
    nome             varchar(120) NOT NULL,
    nome_curto       varchar(30) NOT NULL,
    mes_competencia  smallint CHECK (mes_competencia BETWEEN 1 AND 12), -- null = mensal
    regra_prazo      jsonb NOT NULL,                    -- interpretada por App\Domain\Prazos
    ordem            smallint NOT NULL,
    tipos_aplicaveis tipo_folha[] NOT NULL,
    grupo            varchar(40) NOT NULL DEFAULT 'Outros' -- agrupa na tela de visibilidade: Folha, Guias, 13º salário
);

-- Visibilidade por usuário × serviço nas Rotinas (07/12/2026, regras §3). Sem linha = padrão do papel
-- (gerente e visualizador: todas; colaborador: carteira). Gerente sempre vê tudo.
CREATE TABLE usuario_visibilidade (
    usuario_id      bigint NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    servico_codigo  varchar(10) NOT NULL REFERENCES servicos(codigo),
    escopo          varchar(10) NOT NULL CHECK (escopo IN ('todas', 'carteira', 'nenhuma')),
    atualizado_em   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (usuario_id, servico_codigo)
);
CREATE INDEX ON usuario_visibilidade (servico_codigo);

CREATE TABLE servico_etapas (
    id              bigserial PRIMARY KEY,
    servico_codigo  varchar(10) NOT NULL REFERENCES servicos(codigo),
    tipo_folha      tipo_folha,                      -- null = vale para todos; senão, específica
    ordem           smallint NOT NULL,
    descricao       varchar(120) NOT NULL,
    indica_entrega  boolean NOT NULL DEFAULT false,     -- "Enviada ao cliente" / "Transmitida"
    UNIQUE NULLS NOT DISTINCT (servico_codigo, tipo_folha, ordem)   -- etapas gerais (tipo nulo) também únicas
);

CREATE TABLE empresa_servico_excecoes (
    empresa_id      bigint NOT NULL REFERENCES empresas(id),
    servico_codigo  varchar(10) NOT NULL REFERENCES servicos(codigo),
    motivo          text,
    PRIMARY KEY (empresa_id, servico_codigo)
);
CREATE INDEX ON empresa_servico_excecoes (servico_codigo);

CREATE TABLE feriados (
    data         date PRIMARY KEY,
    descricao    varchar(80) NOT NULL,
    abrangencia  varchar(20) NOT NULL DEFAULT 'nacional'  -- nacional, estadual, municipal, ponto_facultativo
);

-- ---------------------------------------------------------------- competências e registros
CREATE TABLE competencias (
    id           bigserial PRIMARY KEY,
    referencia   date NOT NULL UNIQUE CHECK (extract(day FROM referencia) = 1),
    status       status_competencia NOT NULL DEFAULT 'aberta',
    aberta_em    timestamptz NOT NULL DEFAULT now(),
    aberta_por   bigint REFERENCES usuarios(id),
    fechada_em   timestamptz,
    fechada_por  bigint REFERENCES usuarios(id),
    CHECK ((status = 'fechada') = (fechada_em IS NOT NULL AND fechada_por IS NOT NULL))
);
CREATE INDEX ON competencias (aberta_por);
CREATE INDEX ON competencias (fechada_por);

-- Um registro por empresa × serviço × competência.
CREATE TABLE registros (
    id                   bigserial PRIMARY KEY,
    competencia_id       bigint NOT NULL REFERENCES competencias(id),
    empresa_id           bigint NOT NULL REFERENCES empresas(id),
    servico_codigo       varchar(10) NOT NULL REFERENCES servicos(codigo),
    status               status_atividade NOT NULL DEFAULT 'pendente',
    prazo_base           date,                          -- data pela regra, antes do ajuste de dia útil
    prazo                date,                          -- data efetiva (próximo dia útil)
    responsavel_id       bigint REFERENCES usuarios(id),
    data_inicio          date,
    data_conclusao       date,
    entrega_confirmada   boolean NOT NULL DEFAULT false,
    pendencias           text,
    observacoes          text,
    atualizado_por       bigint REFERENCES usuarios(id),
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    tipo_folha           tipo_folha NOT NULL,             -- da empresa na abertura (congela prazo e etapas)
    revisado_em          timestamptz,                     -- check "Revisado" da revisão interna (02/12/2026)
    revisado_por_id      bigint REFERENCES usuarios(id),
    auditado_em          timestamptz,                     -- check "Auditado" da auditoria (08/12/2026)
    auditado_por_id      bigint REFERENCES usuarios(id),
    UNIQUE (competencia_id, empresa_id, servico_codigo),
    CHECK (status <> 'concluida' OR (entrega_confirmada AND data_conclusao IS NOT NULL)),
    CHECK (status <> 'aguardando_documentacao' OR coalesce(trim(pendencias), '') <> ''),
    CONSTRAINT registros_revisado_completo CHECK ((revisado_em IS NULL) = (revisado_por_id IS NULL)),
    CONSTRAINT registros_revisado_so_revisao_ou_concluida CHECK (revisado_em IS NULL OR status IN ('revisao_interna', 'concluida')),
    CONSTRAINT registros_auditado_completo CHECK ((auditado_em IS NULL) = (auditado_por_id IS NULL)),
    CONSTRAINT registros_auditado_so_revisao_ou_concluida CHECK (auditado_em IS NULL OR status IN ('revisao_interna', 'concluida')),
    CONSTRAINT registros_auditado_exige_revisado CHECK (auditado_em IS NULL OR revisado_em IS NOT NULL)
);
CREATE INDEX ON registros (competencia_id, servico_codigo, status);
CREATE INDEX ON registros (responsavel_id) WHERE status NOT IN ('concluida', 'nao_aplicavel', 'suspensa');
CREATE INDEX ON registros (prazo) WHERE status NOT IN ('concluida', 'nao_aplicavel', 'suspensa');
CREATE INDEX ON registros (empresa_id);
CREATE INDEX ON registros (servico_codigo);
CREATE INDEX ON registros (atualizado_por);
CREATE INDEX registros_revisado_por_id_idx ON registros (revisado_por_id);
CREATE INDEX registros_auditado_por_id_idx ON registros (auditado_por_id);

CREATE TABLE registro_etapas (
    registro_id   bigint NOT NULL REFERENCES registros(id) ON DELETE CASCADE,
    etapa_id      bigint NOT NULL REFERENCES servico_etapas(id),
    concluida     boolean NOT NULL DEFAULT false,
    concluida_em  timestamptz,
    concluida_por bigint REFERENCES usuarios(id),
    PRIMARY KEY (registro_id, etapa_id)
);
CREATE INDEX ON registro_etapas (etapa_id);
CREATE INDEX ON registro_etapas (concluida_por);

-- Competência fechada é somente leitura: o banco recusa escrita em registros/etapas dela.
CREATE OR REPLACE FUNCTION bloquear_competencia_fechada() RETURNS trigger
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
        FROM registros r
        WHERE r.id IN (
            CASE WHEN TG_OP = 'DELETE' THEN OLD.registro_id ELSE NEW.registro_id END,
            CASE WHEN TG_OP = 'UPDATE' THEN OLD.registro_id ELSE NULL END
        );
    END IF;

    -- Trava a linha da competência (FOR SHARE) SEM filtrar por status: assim a escrita espera
    -- um fechamento em andamento (FOR UPDATE) e, depois dele, lê o status já confirmado.
    -- Filtrar por status antes de travar avaliaria a versão antiga ('aberta') e não esperaria.
    SELECT coalesce(bool_or(t.status = 'fechada'), false) INTO v_fechada
    FROM (SELECT c.status FROM competencias c WHERE c.id = ANY (v_competencias) FOR SHARE) t;

    IF v_fechada THEN
        RAISE EXCEPTION 'Competência fechada: somente leitura. Só a gerência pode reabrir.'
            USING ERRCODE = 'check_violation', HINT = 'bloquear_competencia_fechada';
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;
    RETURN NEW;
END $$;

DO $$ BEGIN
    EXECUTE format('ALTER FUNCTION bloquear_competencia_fechada() SET search_path = %I, pg_temp', current_schema());
END $$;

CREATE TRIGGER registros_bloquear_competencia_fechada
    BEFORE INSERT OR UPDATE OR DELETE ON registros
    FOR EACH ROW EXECUTE FUNCTION bloquear_competencia_fechada();

CREATE TRIGGER registro_etapas_bloquear_competencia_fechada
    BEFORE INSERT OR UPDATE OR DELETE ON registro_etapas
    FOR EACH ROW EXECUTE FUNCTION bloquear_competencia_fechada();

-- ---------------------------------------------------------------- solicitações por demanda
CREATE TABLE solicitacoes (
    id                         bigserial PRIMARY KEY,
    tipo                       tipo_solicitacao NOT NULL,
    empresa_id                 bigint REFERENCES empresas(id),   -- null enquanto "cliente a confirmar"
    funcionario_nome           varchar(150),
    titulo                     varchar(250),
    canal                      varchar(40) NOT NULL,                -- onvio, email, digisac, outro
    recebida_em                date NOT NULL,
    documentacao_completa      boolean NOT NULL DEFAULT true,
    documentacao_completa_em   date,
    documentacao_pendente      text,
    prazo                      date,                                -- null enquanto documentação incompleta
    responsavel_id             bigint REFERENCES usuarios(id),
    status                     status_atividade NOT NULL DEFAULT 'pendente',
    entrega_confirmada         boolean NOT NULL DEFAULT false,
    concluida_em               date,
    onvio_id                   varchar(40) UNIQUE,                  -- vínculo com onvio_solicitacoes
    observacoes                text,
    criada_por                 bigint REFERENCES usuarios(id),
    created_at                 timestamptz NOT NULL DEFAULT now(),
    updated_at                 timestamptz NOT NULL DEFAULT now(),
    revisado_em                timestamptz,                         -- check "Revisado" da revisão interna (02/12/2026)
    revisado_por_id            bigint REFERENCES usuarios(id),
    auditado_em                timestamptz,                         -- check "Auditado" da auditoria (08/12/2026)
    auditado_por_id            bigint REFERENCES usuarios(id),
    CHECK (status <> 'concluida' OR (entrega_confirmada AND concluida_em IS NOT NULL)),
    CHECK (status <> 'aguardando_documentacao' OR coalesce(trim(documentacao_pendente), '') <> ''),
    CHECK (documentacao_completa OR documentacao_completa_em IS NOT NULL OR prazo IS NULL),  -- incompleta = sem prazo
    CONSTRAINT solicitacoes_documentacao_apos_recebimento CHECK (documentacao_completa_em IS NULL OR documentacao_completa_em >= recebida_em),
    CONSTRAINT solicitacoes_conclusao_apos_recebimento CHECK (concluida_em IS NULL OR concluida_em >= recebida_em),
    CONSTRAINT solicitacoes_sem_nao_aplicavel CHECK (status <> 'nao_aplicavel'),
    CONSTRAINT solicitacoes_conclusao_so_concluida CHECK (concluida_em IS NULL OR status = 'concluida'),
    CONSTRAINT solicitacoes_completa_sem_data CHECK (NOT (documentacao_completa AND documentacao_completa_em IS NOT NULL)),
    CONSTRAINT solicitacoes_concluida_documentacao_completa CHECK (status <> 'concluida' OR documentacao_completa OR documentacao_completa_em IS NOT NULL),
    CONSTRAINT solicitacoes_revisado_completo CHECK ((revisado_em IS NULL) = (revisado_por_id IS NULL)),
    CONSTRAINT solicitacoes_revisado_so_revisao_ou_concluida CHECK (revisado_em IS NULL OR status IN ('revisao_interna', 'concluida')),
    CONSTRAINT solicitacoes_auditado_completo CHECK ((auditado_em IS NULL) = (auditado_por_id IS NULL)),
    CONSTRAINT solicitacoes_auditado_so_revisao_ou_concluida CHECK (auditado_em IS NULL OR status IN ('revisao_interna', 'concluida')),
    CONSTRAINT solicitacoes_auditado_exige_revisado CHECK (auditado_em IS NULL OR revisado_em IS NOT NULL)
);
CREATE INDEX ON solicitacoes (status, prazo);
CREATE INDEX ON solicitacoes (empresa_id);
CREATE INDEX ON solicitacoes (responsavel_id);
CREATE INDEX ON solicitacoes (criada_por);
CREATE INDEX solicitacoes_revisado_por_id_idx ON solicitacoes (revisado_por_id);
CREATE INDEX solicitacoes_auditado_por_id_idx ON solicitacoes (auditado_por_id);

CREATE TABLE solicitacao_etapas (
    solicitacao_id bigint NOT NULL REFERENCES solicitacoes(id) ON DELETE CASCADE,
    ordem          smallint NOT NULL,
    descricao      varchar(120) NOT NULL,
    concluida      boolean NOT NULL DEFAULT false,
    concluida_em   timestamptz,
    concluida_por  bigint REFERENCES usuarios(id),
    indica_entrega boolean NOT NULL DEFAULT false,   -- etapa de entrega ao cliente (copiada do modelo)
    PRIMARY KEY (solicitacao_id, ordem)
);
CREATE INDEX ON solicitacao_etapas (concluida_por);

-- Checklist de cada tipo de solicitação, copiado para solicitacao_etapas na criação.
CREATE TABLE solicitacao_modelo_etapas (
    tipo            tipo_solicitacao NOT NULL,
    ordem           smallint NOT NULL,
    descricao       varchar(120) NOT NULL,
    indica_entrega  boolean NOT NULL DEFAULT false,
    PRIMARY KEY (tipo, ordem)
);

-- ---------------------------------------------------------------- auditoria
CREATE TABLE historico (
    id              bigserial PRIMARY KEY,
    entidade        varchar(40) NOT NULL,    -- registro, solicitacao, empresa, competencia, feriado, usuario
    entidade_id     bigint NOT NULL,
    acao            varchar(40) NOT NULL,    -- status, responsavel, etapa, cadastro, abertura, fechamento...
    valor_anterior  jsonb,
    valor_novo      jsonb,
    usuario_id      bigint REFERENCES usuarios(id),
    ocorrido_em     timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON historico (entidade, entidade_id, ocorrido_em DESC);
CREATE INDEX ON historico (usuario_id);

-- ---------------------------------------------------------------- integração Onvio (escrita pelo n8n)
CREATE TABLE onvio_solicitacoes (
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
-- sino do Onvio: não vistos (ultimo_evento_em > usuarios.onvio_visto_em) e max() ao marcar como visto (02/12/2026)
CREATE INDEX onvio_solicitacoes_ultimo_evento_em_idx ON onvio_solicitacoes (ultimo_evento_em);

CREATE TABLE onvio_eventos (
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
CREATE INDEX ON onvio_eventos (onvio_id, recebido_em DESC);

-- ---------------------------------------------------------------- conferência Acessórias
-- Fotografia SOMENTE LEITURA das entregas do Acessórias (folha, fgts, inss) — regras-negocio.md §6c.
-- Nunca altera registros/historico. Sem trigger de competência fechada e sem GRANT ao n8n.
-- LGPD: não guarda comentários do Acessórias nem o token.
-- competencia NÃO é FK de competencias: pode-se conferir mês que não existe no sistema.

-- Uma linha por execução.
CREATE TABLE acessorias_sincronizacoes (
    id                   bigserial PRIMARY KEY,
    competencia          date NOT NULL,                      -- 1º dia do mês
    origem               varchar(10) NOT NULL,               -- agendada, manual
    disparada_por        bigint REFERENCES usuarios(id),     -- obrigatório quando manual
    iniciada_em          timestamptz NOT NULL DEFAULT now(),
    concluida_em         timestamptz,
    situacao             varchar(15) NOT NULL DEFAULT 'em_andamento', -- em_andamento, concluida, falhou
    empresas_consultadas integer NOT NULL DEFAULT 0,
    entregas_lidas       integer NOT NULL DEFAULT 0,
    erros                integer NOT NULL DEFAULT 0,
    mensagem_erro        text,                               -- só texto técnico, sem dados de cliente
    CONSTRAINT acessorias_sincronizacoes_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
    CONSTRAINT acessorias_sincronizacoes_origem_check CHECK (origem IN ('agendada', 'manual')),
    CONSTRAINT acessorias_sincronizacoes_manual_check CHECK (origem <> 'manual' OR disparada_por IS NOT NULL),
    CONSTRAINT acessorias_sincronizacoes_situacao_check CHECK (situacao IN ('em_andamento', 'concluida', 'falhou')),
    CONSTRAINT acessorias_sincronizacoes_conclusao_check CHECK ((situacao = 'em_andamento') = (concluida_em IS NULL)),
    CONSTRAINT acessorias_sincronizacoes_periodo_check CHECK (concluida_em IS NULL OR concluida_em >= iniciada_em),
    CONSTRAINT acessorias_sincronizacoes_contadores_check CHECK (empresas_consultadas >= 0 AND entregas_lidas >= 0 AND erros >= 0)
);
CREATE INDEX acessorias_sincronizacoes_competencia_idx ON acessorias_sincronizacoes (competencia, iniciada_em DESC);
CREATE INDEX acessorias_sincronizacoes_disparada_por_idx ON acessorias_sincronizacoes (disparada_por);
-- No máximo uma execução em andamento por competência.
CREATE UNIQUE INDEX acessorias_sincronizacoes_uma_em_andamento ON acessorias_sincronizacoes (competencia) WHERE situacao = 'em_andamento';
COMMENT ON TABLE acessorias_sincronizacoes IS 'Execuções da leitura do Acessórias (só leitura). No máximo uma em andamento por competência. mensagem_erro: só texto técnico, sem dados de cliente.';

-- Última consulta de cada empresa na competência (upsert). Sem linha = não consultada.
CREATE TABLE acessorias_consultas (
    id                bigserial PRIMARY KEY,
    competencia       date NOT NULL,
    empresa_id        bigint NOT NULL REFERENCES empresas(id),
    documento         varchar(14) NOT NULL,                  -- CPF (11) ou CNPJ (14), sem máscara; aceita CNPJ alfanumérico
    sincronizacao_id  bigint NOT NULL REFERENCES acessorias_sincronizacoes(id),
    consultado_em     timestamptz NOT NULL,
    resultado         varchar(10) NOT NULL,                  -- ok, sem_dados ("Nenhum dado encontrado."), erro
    CONSTRAINT acessorias_consultas_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
    CONSTRAINT acessorias_consultas_documento_check CHECK (documento ~ '^([0-9]{11}|[0-9A-Z]{12}[0-9]{2})$'),
    CONSTRAINT acessorias_consultas_resultado_check CHECK (resultado IN ('ok', 'sem_dados', 'erro')),
    CONSTRAINT acessorias_consultas_unica UNIQUE (competencia, empresa_id)
);
CREATE INDEX acessorias_consultas_empresa_idx ON acessorias_consultas (empresa_id);
CREATE INDEX acessorias_consultas_sincronizacao_idx ON acessorias_consultas (sincronizacao_id);
COMMENT ON TABLE acessorias_consultas IS 'Última consulta ao Acessórias de cada empresa na competência (upsert por competencia, empresa_id). Sem linha = não consultada.';

-- Fotografia das entregas mapeadas. SEM UNIQUE por (competencia, empresa_id, servico_codigo): mais de uma
-- linha para a mesma chave = "verificar" na tela. A cada consulta, as linhas da competência × empresa são
-- substituídas (DELETE + INSERT na mesma transação). GUIA DAE (doméstica) vira uma linha para fgts e outra para inss.
CREATE TABLE acessorias_entregas (
    id                bigserial PRIMARY KEY,
    competencia       date NOT NULL,
    empresa_id        bigint NOT NULL REFERENCES empresas(id),
    servico_codigo    varchar(10) NOT NULL REFERENCES servicos(codigo), -- folha, fgts, inss
    obrigacao         varchar(120) NOT NULL,                 -- nome no Acessórias
    status_acs        varchar(40) NOT NULL,                  -- texto cru: Ent. antecipada, Atrasada!...
    prazo_tecnico     date,                                  -- EntDtPrazo (informativo)
    atraso_a_partir   date,                                  -- EntDtAtraso (informativo)
    enviado_em        date,                                  -- EntDtEntrega; NULL quando 0000-00-00
    finalizado_em     timestamptz,                           -- EntDtFinalizacao
    guia_lida         boolean NOT NULL DEFAULT false,        -- EntGuiaLida preenchido (sem data)
    sincronizacao_id  bigint NOT NULL REFERENCES acessorias_sincronizacoes(id),
    consultado_em     timestamptz NOT NULL,
    -- 25/11/2026: EntID, responsável interno e resumo do histórico (interpretado; texto cru nunca é gravado)
    ent_id                   bigint,                         -- Config.EntID (estável)
    responsavel_entrega      varchar(120),                   -- funcionário do escritório (RespEntrega)
    enviada_em               timestamptz,                    -- último "Guia enviada" do histórico
    canal_envio              varchar(20),                    -- agendamento | email | whatsapp | email_whatsapp
    primeira_visualizacao_em timestamptz,                    -- 1ª linha "acessou o arquivo"
    ultima_visualizacao_em   timestamptz,
    visualizacoes            integer NOT NULL DEFAULT 0,
    CONSTRAINT acessorias_entregas_competencia_dia_1_check CHECK (extract(day FROM competencia) = 1),
    CONSTRAINT acessorias_entregas_ent_id_check CHECK (ent_id IS NULL OR ent_id > 0),
    CONSTRAINT acessorias_entregas_canal_envio_check
        CHECK (canal_envio IS NULL OR (canal_envio IN ('agendamento', 'email', 'whatsapp', 'email_whatsapp') AND enviada_em IS NOT NULL)),
    CONSTRAINT acessorias_entregas_visualizacoes_check CHECK (
        visualizacoes >= 0
        AND (visualizacoes = 0) = (primeira_visualizacao_em IS NULL)
        AND (primeira_visualizacao_em IS NULL) = (ultima_visualizacao_em IS NULL)
        AND (ultima_visualizacao_em IS NULL OR ultima_visualizacao_em >= primeira_visualizacao_em)
    )
);
CREATE INDEX acessorias_entregas_chave_idx ON acessorias_entregas (competencia, empresa_id, servico_codigo);
CREATE INDEX acessorias_entregas_competencia_servico_idx ON acessorias_entregas (competencia, servico_codigo);
CREATE INDEX acessorias_entregas_empresa_idx ON acessorias_entregas (empresa_id);
CREATE INDEX acessorias_entregas_servico_idx ON acessorias_entregas (servico_codigo);
CREATE INDEX acessorias_entregas_sincronizacao_idx ON acessorias_entregas (sincronizacao_id);
COMMENT ON TABLE acessorias_entregas IS 'Fotografia das entregas do Acessórias (só leitura). Sem UNIQUE por competência × empresa × serviço: mais de uma linha = verificar. A cada consulta as linhas da competência × empresa são substituídas (DELETE + INSERT na mesma transação). Não guarda comentários (LGPD).';
COMMENT ON COLUMN acessorias_entregas.servico_codigo IS 'folha, fgts ou inss. GUIA DAE (doméstica) gera uma linha para fgts e outra para inss.';
COMMENT ON COLUMN acessorias_entregas.status_acs IS 'Texto cru do Acessórias (ex.: Ent. antecipada, Atrasada!).';
COMMENT ON COLUMN acessorias_entregas.prazo_tecnico IS 'EntDtPrazo (informativo; o prazo de referência é o interno).';
COMMENT ON COLUMN acessorias_entregas.atraso_a_partir IS 'EntDtAtraso (informativo).';
COMMENT ON COLUMN acessorias_entregas.enviado_em IS 'EntDtEntrega; NULL quando 0000-00-00 (não enviado).';
COMMENT ON COLUMN acessorias_entregas.guia_lida IS 'EntGuiaLida preenchido (a API não informa a data da leitura).';
CREATE INDEX acessorias_entregas_ent_id_idx ON acessorias_entregas (competencia, empresa_id, ent_id);
COMMENT ON COLUMN acessorias_entregas.ent_id IS 'Config.EntID: id único e estável da entrega no Acessórias. GUIA DAE (fgts + inss) tem o mesmo ent_id nas duas linhas.';
COMMENT ON COLUMN acessorias_entregas.responsavel_entrega IS 'Funcionário do ESCRITÓRIO que fez a entrega (RespEntrega). Nunca dado do cliente.';
COMMENT ON COLUMN acessorias_entregas.enviada_em IS 'Último envio da guia segundo o histórico (linha "Guia enviada"). Pode diferir de enviado_em (EntDtEntrega).';
COMMENT ON COLUMN acessorias_entregas.canal_envio IS 'Canal do último envio: agendamento, email, whatsapp, email_whatsapp; NULL se o histórico não diz.';
COMMENT ON COLUMN acessorias_entregas.primeira_visualizacao_em IS '1ª linha "acessou o arquivo" do histórico (só registrada no acesso pelo link do e-mail).';
COMMENT ON COLUMN acessorias_entregas.ultima_visualizacao_em IS 'Última linha "acessou o arquivo" do histórico.';
COMMENT ON COLUMN acessorias_entregas.visualizacoes IS 'Quantidade de linhas "acessou o arquivo" no histórico. 0 com guia_lida = aberta por outro meio (data não registrada).';

-- Linha do tempo de cada entrega, interpretada do histórico do Acessórias. Substituída junto com a fotografia
-- da competência × empresa. LGPD: só datas, tipo, situação, canal e "tem anexo" — nunca nome, e-mail, telefone,
-- IP, nome de arquivo ou texto livre.
CREATE TABLE acessorias_entrega_eventos (
    id                bigserial PRIMARY KEY,
    competencia       date NOT NULL,
    empresa_id        bigint NOT NULL REFERENCES empresas(id),
    ent_id            bigint NOT NULL,
    ocorrido_em       timestamptz NOT NULL,
    tipo              varchar(15) NOT NULL,                  -- status | envio | visualizacao | anexo | outro
    status_de         varchar(40),                           -- só valores conhecidos de situação
    status_para       varchar(40),
    canal             varchar(20),                           -- envio: agendamento/email/whatsapp/email_whatsapp; visualização: link_email
    com_anexo         boolean,                               -- só status/anexo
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
);
CREATE INDEX acessorias_entrega_eventos_chave_idx ON acessorias_entrega_eventos (competencia, empresa_id, ent_id, ocorrido_em);
CREATE INDEX acessorias_entrega_eventos_empresa_idx ON acessorias_entrega_eventos (empresa_id);
CREATE INDEX acessorias_entrega_eventos_sincronizacao_idx ON acessorias_entrega_eventos (sincronizacao_id);
COMMENT ON TABLE acessorias_entrega_eventos IS 'Linha do tempo de cada entrega do Acessórias, interpretada do histórico (só leitura). Substituída junto com a fotografia da competência × empresa. LGPD: sem nome, e-mail, telefone, IP, arquivo ou texto livre.';
COMMENT ON COLUMN acessorias_entrega_eventos.tipo IS 'status (mudança de situação), envio (guia enviada), visualizacao (acessou o arquivo), anexo, outro (linha não reconhecida, só a data).';
COMMENT ON COLUMN acessorias_entrega_eventos.com_anexo IS 'Só em status/anexo: o registro trouxe anexo. NULL nos demais tipos.';

-- Acompanhamento PERSISTENTE da leitura da guia (visualização detectada pelo sistema). NÃO é apagado quando a
-- fotografia é substituída. Único por competência × empresa × ent_id (documento repetido = mesmo ent_id em duas empresas).
CREATE TABLE acessorias_leituras (
    id                               bigserial PRIMARY KEY,
    competencia                      date NOT NULL,
    empresa_id                       bigint NOT NULL REFERENCES empresas(id),
    ent_id                           bigint NOT NULL,
    nao_lida_visto_em                timestamptz,             -- última sincronização em que estava não lida
    lida_detectada_em                timestamptz,             -- primeira sincronização em que apareceu lida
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
);
CREATE INDEX acessorias_leituras_empresa_idx ON acessorias_leituras (empresa_id);
COMMENT ON TABLE acessorias_leituras IS 'Acompanhamento persistente da leitura da guia (visualização detectada pelo sistema, §6c). NÃO é apagada quando a fotografia é substituída. Único por competência × empresa × ent_id (documento repetido entre empresas = mesmo ent_id).';
COMMENT ON COLUMN acessorias_leituras.nao_lida_visto_em IS 'Última sincronização em que a guia estava não lida (deixa de mudar depois que foi lida).';
COMMENT ON COLUMN acessorias_leituras.lida_detectada_em IS 'Primeira sincronização em que a guia apareceu lida. A leitura aconteceu entre nao_lida_visto_em e este instante.';
COMMENT ON COLUMN acessorias_leituras.lida_no_primeiro_acompanhamento IS 'A guia já estava lida na primeira consulta: lida antes do acompanhamento.';

-- ---------------------------------------------------------------- visões
-- Situação efetiva (inclui "em_atraso" calculado). Status finais nunca ficam em atraso.
CREATE VIEW v_registros_situacao AS
SELECT r.*,
       CASE WHEN r.status IN ('concluida', 'nao_aplicavel', 'suspensa') THEN r.status::text
            WHEN r.prazo IS NOT NULL AND r.prazo < current_date THEN 'em_atraso'
            ELSE r.status::text END AS situacao
FROM registros r;

CREATE VIEW v_pendencias_onvio AS
SELECT s.*, e.id AS empresa_id
FROM onvio_solicitacoes s
LEFT JOIN empresas e ON s.cliente_ok AND e.codigo = s.cod_cliente
WHERE s.status <> 'Concluída';

-- ---------------------------------------------------------------- acesso do n8n
-- O n8n só interpreta o e-mail e chama registrar_evento_onvio(jsonb) (docs/integracao-onvio-n8n.md).
CREATE OR REPLACE FUNCTION normalizar_nome(p text) RETURNS text
LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
    SELECT btrim(regexp_replace(regexp_replace(regexp_replace(
        upper(translate(coalesce(p, ''),
            'áàâãäéèêëíìîïóòôõöúùûüçñÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑ',
            'aaaaaeeeeiiiiooooouuuucnAAAAAEEEEIIIIOOOOOUUUUCN')),
        '[^A-Z0-9 ]', ' ', 'g'),
        '\m(LTDA|ME|EPP|EIRELI|S ?A|SS|S S|MATRIZ|FILIAL)\M', ' ', 'g'),
        '\s+', ' ', 'g'))
$$;

CREATE OR REPLACE FUNCTION registrar_evento_onvio(p jsonb) RETURNS text
LANGUAGE plpgsql SECURITY DEFINER AS $$
DECLARE
    v_onvio   text := upper(btrim(coalesce(p->>'onvio_id', '')));
    v_evento  text := coalesce(nullif(btrim(p->>'evento'), ''), 'outro');
    v_em      timestamptz;
    v_tipo    text := left(coalesce(nullif(btrim(p->>'tipo'), ''), 'Verificar'), 60);
    v_subtipo text := left(nullif(btrim(p->>'subtipo'), ''), 80);
    v_titulo  text := left(nullif(btrim(p->>'titulo'), ''), 250);
    v_cliente text := left(nullif(btrim(p->>'cliente_onvio'), ''), 200);
    v_link    text := btrim(coalesce(p->>'link', ''));
    v_assunto text := left(nullif(btrim(p->>'assunto'), ''), 250);
    v_msg     text := left(nullif(btrim(p->>'message_id'), ''), 250);
    v_status  text;
    v_alvo    text;
    v_cand    text;
    v_cods    text[];
    v_resp    text;
    v_id      bigint;
BEGIN
    IF v_onvio !~ '^[0-9A-F]{32}$' THEN
        RAISE EXCEPTION 'onvio_id inválido' USING ERRCODE = 'invalid_parameter_value';
    END IF;
    IF v_link !~ '^https://onvio\.com\.br/br-portal-do-cliente/service-requesting/' THEN
        RAISE EXCEPTION 'link do Onvio inválido' USING ERRCODE = 'invalid_parameter_value';
    END IF;
    BEGIN
        v_em := (p->>'recebido_em')::timestamptz;
    EXCEPTION WHEN others THEN
        v_em := NULL;
    END;
    IF v_em IS NULL THEN
        RAISE EXCEPTION 'recebido_em inválido' USING ERRCODE = 'invalid_parameter_value';
    END IF;
    -- Data futura (cabeçalho Date errado) congelaria o aviso: todo evento real pareceria "fora de ordem".
    IF v_em > now() + interval '1 day' THEN
        RAISE EXCEPTION 'recebido_em no futuro' USING ERRCODE = 'invalid_parameter_value';
    END IF;
    IF v_evento NOT IN ('cadastrada', 'tramite', 'concluida', 'outro') THEN
        v_evento := 'outro';
    END IF;
    v_status := CASE v_evento WHEN 'cadastrada' THEN 'Aguardando escritório' WHEN 'tramite' THEN 'Nova movimentação'
                              WHEN 'concluida' THEN 'Concluída' ELSE 'Verificar' END;
    -- Sem message_id: chave derivada do próprio aviso (mesmo aviso → mesma chave).
    -- Chave independente do fuso da sessão (n8n em UTC × Laravel em America/Sao_Paulo).
    v_msg := coalesce(v_msg, 'sem-id:' || md5(v_onvio || '|' || v_evento || '|' || extract(epoch FROM v_em)::text));

    -- Cliente: nome normalizado igual; senão prefixo em qualquer direção (skill integracao-onvio).
    v_alvo := normalizar_nome(v_cliente);
    IF v_alvo <> '' THEN
        SELECT array_agg(DISTINCT e.codigo ORDER BY e.codigo) INTO v_cods
        FROM empresas e WHERE e.ativo AND normalizar_nome(e.razao_social) = v_alvo;
        IF v_cods IS NULL THEN
            SELECT array_agg(DISTINCT e.codigo ORDER BY e.codigo) INTO v_cods
            FROM empresas e, LATERAL (SELECT normalizar_nome(e.razao_social) AS n) x
            WHERE e.ativo AND x.n <> '' AND (x.n LIKE v_alvo || ' %' OR v_alvo LIKE x.n || ' %');
        END IF;
    END IF;
    -- Candidatos: só códigos inteiros; se não couberem em 80 caracteres, nenhum (escolha pela carteira toda).
    v_cand := array_to_string(v_cods, '|');
    IF length(v_cand) > 80 THEN
        v_cand := NULL;
    END IF;
    IF cardinality(v_cods) = 1 THEN
        SELECT u.nome INTO v_resp
        FROM empresas e
        LEFT JOIN usuarios u ON u.id = e.analista_id  -- analista faz todas as obrigações, inclusive rescisão (24/11/2026)
        WHERE e.codigo = v_cods[1];
    END IF;

    INSERT INTO onvio_eventos (onvio_id, evento, tipo, subtipo, titulo, cliente_onvio, cod_cliente, recebido_em, assunto, message_id)
    VALUES (v_onvio, v_evento, v_tipo, v_subtipo, v_titulo, v_cliente, v_cand, v_em, v_assunto, v_msg)
    ON CONFLICT (message_id) DO NOTHING
    RETURNING id INTO v_id;
    IF v_id IS NULL THEN
        RETURN 'duplicado';
    END IF;

    INSERT INTO onvio_solicitacoes AS s
        (onvio_id, tipo, subtipo, titulo, cliente_onvio, cod_cliente, cliente_ok, responsavel, status,
         ultimo_evento, ultimo_evento_em, aberta_em, link, lida, updated_at)
    VALUES (v_onvio, v_tipo, v_subtipo, v_titulo, v_cliente, v_cand,
            coalesce(cardinality(v_cods) = 1, false), left(v_resp, 80), v_status,
            v_evento, v_em, CASE WHEN v_evento = 'cadastrada' THEN v_em END, v_link, false, now())
    ON CONFLICT (onvio_id) DO UPDATE SET
        -- Descrição e link: do evento mais recente; evento atrasado só preenche o que estiver vazio.
        tipo          = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN EXCLUDED.tipo ELSE s.tipo END,
        subtipo       = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN coalesce(EXCLUDED.subtipo, s.subtipo) ELSE coalesce(s.subtipo, EXCLUDED.subtipo) END,
        titulo        = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN coalesce(EXCLUDED.titulo, s.titulo) ELSE coalesce(s.titulo, EXCLUDED.titulo) END,
        cliente_onvio = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN coalesce(EXCLUDED.cliente_onvio, s.cliente_onvio) ELSE coalesce(s.cliente_onvio, EXCLUDED.cliente_onvio) END,
        -- Cliente confirmado (pelo casamento ou pelo DP) nunca é sobrescrito.
        cod_cliente   = CASE WHEN s.cliente_ok THEN s.cod_cliente ELSE coalesce(EXCLUDED.cod_cliente, s.cod_cliente) END,
        responsavel   = CASE WHEN s.cliente_ok THEN s.responsavel ELSE EXCLUDED.responsavel END,
        cliente_ok    = s.cliente_ok OR EXCLUDED.cliente_ok,
        -- Evento que chega fora de ordem (mais antigo) não muda status nem conferência.
        status           = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN EXCLUDED.status ELSE s.status END,
        ultimo_evento    = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN EXCLUDED.ultimo_evento ELSE s.ultimo_evento END,
        ultimo_evento_em = greatest(EXCLUDED.ultimo_evento_em, s.ultimo_evento_em),
        lida             = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN false ELSE s.lida END,
        lida_por         = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN NULL ELSE s.lida_por END,
        lida_em          = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN NULL ELSE s.lida_em END,
        aberta_em        = coalesce(s.aberta_em, EXCLUDED.aberta_em),
        link             = CASE WHEN EXCLUDED.ultimo_evento_em >= s.ultimo_evento_em THEN EXCLUDED.link ELSE s.link END,
        updated_at       = now();

    RETURN 'registrado';
END $$;

-- Função com privilégios do dono: search_path fixo no schema do sistema e pg_temp por último.
DO $$ BEGIN
    EXECUTE format('ALTER FUNCTION registrar_evento_onvio(jsonb) SET search_path = %I, pg_temp', current_schema());
END $$;

REVOKE ALL ON FUNCTION registrar_evento_onvio(jsonb) FROM PUBLIC;

-- Usuário do n8n: só executa a função. LOGIN e senha são definidos no servidor (docs/integracao-onvio-n8n.md).
-- Sem permissão para criar papéis (ex. Postgres gerenciado), só avisa: o DBA cria o papel e repete os GRANTs.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'n8n_writer') THEN
        BEGIN
            CREATE ROLE n8n_writer NOLOGIN;
        EXCEPTION WHEN insufficient_privilege THEN
            RAISE NOTICE 'Sem permissão para criar o papel n8n_writer: peça ao DBA (docs/integracao-onvio-n8n.md).';
        END;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'n8n_writer') THEN
        EXECUTE format('GRANT USAGE ON SCHEMA %I TO n8n_writer', current_schema());
        GRANT EXECUTE ON FUNCTION registrar_evento_onvio(jsonb) TO n8n_writer;
    END IF;
END $$;
-- No servidor (fora do git): ALTER ROLE n8n_writer LOGIN PASSWORD '...';
