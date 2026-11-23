<?php

namespace App\Domain\Prazos;

use DateTimeInterface;

/**
 * "Em atraso" é calculado, nunca gravado: prazo < hoje e status não final.
 */
final class Situacao
{
    public const STATUS_FINAIS = ['concluida', 'nao_aplicavel', 'suspensa'];

    public const EM_ATRASO = 'em_atraso';

    public static function emAtraso(DateTimeInterface|string|null $prazo, string $status, DateTimeInterface|string $hoje): bool
    {
        if ($prazo === null || in_array($status, self::STATUS_FINAIS, true)) {
            return false;
        }

        return Data::de($prazo) < Data::de($hoje);
    }

    /** Status efetivo para exibição (igual à view dp.v_registros_situacao). */
    public static function de(DateTimeInterface|string|null $prazo, string $status, DateTimeInterface|string $hoje): string
    {
        return self::emAtraso($prazo, $status, $hoje) ? self::EM_ATRASO : $status;
    }
}
