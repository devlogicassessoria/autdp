<?php

namespace App\Domain\Rotinas;

use App\Domain\Prazos\Situacao;
use Illuminate\Database\Query\Builder;

/**
 * Expressões SQL das situações calculadas (nunca gravadas), sobre registros com alias "r".
 */
final class Indicadores
{
    /** Regras §4: "aguardando validação do cliente" = enviada para validação e ainda não validada. */
    public const ETAPA_ENVIADA_VALIDACAO = 'Enviada para validação';

    public const ETAPA_VALIDADA = 'Validada pelo cliente';

    public const AGUARDANDO_VALIDACAO = 'aguardando_validacao';

    /** Auditoria (08/12/2026): em revisão, com "Revisado", sem "Auditado", de empresa com auditor — a fila do auditor. */
    public const AGUARDANDO_AUDITORIA = 'aguardando_auditoria';

    /** Situação efetiva (igual a v_registros_situacao, mas com "hoje" como parâmetro). Binding: [hoje]. */
    public static function situacaoSql(): string
    {
        $finais = "'".implode("','", Situacao::STATUS_FINAIS)."'";

        return "CASE WHEN r.status IN ({$finais}) THEN r.status::text WHEN r.prazo < ?::date THEN '".Situacao::EM_ATRASO."' ELSE r.status::text END";
    }

    /** Condição booleana de "aguardando validação do cliente". Bindings: [enviada, validada]. */
    public static function aguardandoValidacaoSql(): string
    {
        $finais = "'".implode("','", Situacao::STATUS_FINAIS)."'";

        return "(r.status NOT IN ({$finais})
            AND EXISTS (SELECT 1 FROM registro_etapas a JOIN servico_etapas sa ON sa.id = a.etapa_id
                        WHERE a.registro_id = r.id AND sa.descricao = ? AND a.concluida)
            AND EXISTS (SELECT 1 FROM registro_etapas b JOIN servico_etapas sb ON sb.id = b.etapa_id
                        WHERE b.registro_id = r.id AND sb.descricao = ? AND NOT b.concluida))";
    }

    /** Condição booleana de "aguardando auditoria" sobre registros "r" (sem bindings). */
    public static function aguardandoAuditoriaSql(): string
    {
        return "(r.status = 'revisao_interna' AND r.revisado_em IS NOT NULL AND r.auditado_em IS NULL
            AND EXISTS (SELECT 1 FROM empresas ea WHERE ea.id = r.empresa_id AND ea.auditor_id IS NOT NULL))";
    }

    /** @return list<string> */
    public static function aguardandoValidacaoBindings(): array
    {
        return [self::ETAPA_ENVIADA_VALIDACAO, self::ETAPA_VALIDADA];
    }

    /**
     * Filtro de responsável sobre registros "r": '' todos · 'nenhum' · id do usuário. Outros valores: sem filtro.
     */
    public static function filtrarResponsavel(Builder $q, string $filtro): Builder
    {
        return $q
            ->when($filtro === 'nenhum', fn (Builder $q) => $q->whereNull('r.responsavel_id'))
            ->when(ctype_digit($filtro), fn (Builder $q) => $q->where('r.responsavel_id', (int) $filtro));
    }
}
