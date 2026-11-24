<?php

namespace App\Domain\Acessorias;

/**
 * Leitura do campo Status da entrega no Acessórias (valores observados em 24/11/2026).
 */
final class StatusAcessorias
{
    public const ENVIADO = 'enviado';

    public const NAO_ENVIADO = 'nao_enviado';

    public const DISPENSADA = 'dispensada';

    public const ATRASADA = 'Atrasada!';

    /** Status cru => grupo. Qualquer outro é desconhecido ("verificar"). */
    public const GRUPOS = [
        'Ent. antecipada' => self::ENVIADO,
        'Ent. PzTéc' => self::ENVIADO,
        'Ent. atrasada' => self::ENVIADO,
        'Pendente' => self::NAO_ENVIADO,
        'Prazo técnico' => self::NAO_ENVIADO,
        self::ATRASADA => self::NAO_ENVIADO,
        'Dispensada' => self::DISPENSADA,
    ];

    /** Grupo do status cru, ou null se desconhecido. */
    public static function grupo(string $status): ?string
    {
        return self::GRUPOS[trim($status)] ?? null;
    }

    public static function atrasada(string $status): bool
    {
        return trim($status) === self::ATRASADA;
    }
}
