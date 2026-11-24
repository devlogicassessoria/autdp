<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remove o responsável de rescisões (decisão do DP em 24/11/2026, regras-negocio §5 e §6b):
 * o analista da empresa faz todas as obrigações, inclusive rescisões.
 * - registrar_evento_onvio passa a usar sempre empresas.analista_id como responsável do aviso
 *   (corpo igual ao da migration 2026_11_23_130100, só muda o responsável; CREATE OR REPLACE
 *   mantém dono, grants e SECURITY DEFINER; search_path refixado);
 * - remove o índice, a FK e a coluna empresas.resp_rescisao_id.
 * Não repassa registros nem solicitações existentes (isso é feito pela tela de Clientes, com histórico).
 *
 * down: recria a coluna (nullable, FK usuarios, índice) VAZIA — os valores apagados não voltam —
 * e a versão anterior da função (migration 2026_11_23_130100).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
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
            SQL);

        Schema::table('empresas', function (Blueprint $t) {
            $t->dropForeign(['resp_rescisao_id']);
            $t->dropIndex(['resp_rescisao_id']);
            $t->dropColumn('resp_rescisao_id');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $t) {
            $t->foreignId('resp_rescisao_id')->nullable()->index()->constrained('usuarios');
        });

        // Volta a função à versão da migration 2026_11_23_130100 recriando-a por ela mesma.
        $anterior = require database_path('migrations/2026_11_23_130100_fix_integracao_registrar_evento_onvio.php');
        $anterior->up();
    }
};
