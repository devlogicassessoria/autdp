<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Competência fechada é somente leitura (CLAUDE.md regra 6): qualquer escrita em
 * dp.registros ou dp.registro_etapas de competência fechada é recusada pelo banco,
 * além da Policy na aplicação.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- OR REPLACE: migrate:fresh remove tabelas/triggers, mas não funções.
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
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS registro_etapas_bloquear_competencia_fechada ON dp.registro_etapas;
            DROP TRIGGER IF EXISTS registros_bloquear_competencia_fechada ON dp.registros;
            DROP FUNCTION IF EXISTS dp.bloquear_competencia_fechada();
            SQL);
    }
};
