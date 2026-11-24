<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 4 — integração Onvio. O n8n só interpreta o e-mail e chama registrar_evento_onvio(jsonb);
 * a regra fica aqui, testável (docs/integracao-onvio-n8n.md):
 * - idempotência: o mesmo e-mail (message_id) não gera dois eventos;
 * - upsert por onvio_id; aberta_em só no evento "cadastrada" e nunca sobrescrito;
 * - evento mais antigo que chega atrasado não muda o status nem a conferência;
 * - cliente casado com empresas por nome normalizado; cliente já confirmado pelo DP nunca é sobrescrito;
 * - n8n_writer só executa a função (SECURITY DEFINER), sem ler nem gravar tabelas diretamente.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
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
                IF v_evento NOT IN ('cadastrada', 'tramite', 'concluida', 'outro') THEN
                    v_evento := 'outro';
                END IF;
                v_status := CASE v_evento WHEN 'cadastrada' THEN 'Aguardando escritório' WHEN 'tramite' THEN 'Nova movimentação'
                                          WHEN 'concluida' THEN 'Concluída' ELSE 'Verificar' END;
                -- Sem message_id: chave derivada do próprio aviso (mesmo aviso → mesma chave).
                v_msg := coalesce(v_msg, 'sem-id:' || md5(v_onvio || '|' || v_evento || '|' || v_em::text));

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
                IF cardinality(v_cods) = 1 THEN
                    SELECT u.nome INTO v_resp
                    FROM empresas e
                    LEFT JOIN usuarios u ON u.id = CASE WHEN v_tipo = 'Rescisão' THEN coalesce(e.resp_rescisao_id, e.analista_id) ELSE e.analista_id END
                    WHERE e.codigo = v_cods[1];
                END IF;

                INSERT INTO onvio_eventos (onvio_id, evento, tipo, subtipo, titulo, cliente_onvio, cod_cliente, recebido_em, assunto, message_id)
                VALUES (v_onvio, v_evento, v_tipo, v_subtipo, v_titulo, v_cliente, left(array_to_string(v_cods, '|'), 80), v_em, v_assunto, v_msg)
                ON CONFLICT (message_id) DO NOTHING
                RETURNING id INTO v_id;
                IF v_id IS NULL THEN
                    RETURN 'duplicado';
                END IF;

                INSERT INTO onvio_solicitacoes AS s
                    (onvio_id, tipo, subtipo, titulo, cliente_onvio, cod_cliente, cliente_ok, responsavel, status,
                     ultimo_evento, ultimo_evento_em, aberta_em, link, lida, updated_at)
                VALUES (v_onvio, v_tipo, v_subtipo, v_titulo, v_cliente, left(array_to_string(v_cods, '|'), 80),
                        coalesce(cardinality(v_cods) = 1, false), left(v_resp, 80), v_status,
                        v_evento, v_em, CASE WHEN v_evento = 'cadastrada' THEN v_em END, v_link, false, now())
                ON CONFLICT (onvio_id) DO UPDATE SET
                    tipo          = EXCLUDED.tipo,
                    subtipo       = coalesce(EXCLUDED.subtipo, s.subtipo),
                    titulo        = coalesce(EXCLUDED.titulo, s.titulo),
                    cliente_onvio = coalesce(EXCLUDED.cliente_onvio, s.cliente_onvio),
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
                    link             = EXCLUDED.link,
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
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'n8n_writer') THEN
                    EXECUTE format('REVOKE ALL ON SCHEMA %I FROM n8n_writer', current_schema());
                END IF;
            END $$;
            DROP FUNCTION IF EXISTS registrar_evento_onvio(jsonb);
            DROP FUNCTION IF EXISTS normalizar_nome(text);
            SQL);
    }
};
