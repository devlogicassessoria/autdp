<?php

namespace App\Domain\Acessorias;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Competência "em entrega" (§6c, 25/11/2026): as guias e a folha da competência M são entregues no mês M+1,
 * então a competência em entrega é a do mês ANTERIOR ao de hoje (em 25/11/2026 → 10/2026).
 * Ela entra na atualização automática e é a padrão da tela, mesmo que não exista no sistema.
 */
final class CompetenciaEmEntrega
{
    /** Y-m-d (dia 1) da competência em entrega, no fuso America/Sao_Paulo. */
    public static function referencia(DateTimeInterface|string|null $hoje = null): string
    {
        $base = $hoje === null
            ? Carbon::now('America/Sao_Paulo')
            : Carbon::parse($hoje, 'America/Sao_Paulo');

        return $base->startOfMonth()->subMonthNoOverflow()->format('Y-m-d');
    }
}
