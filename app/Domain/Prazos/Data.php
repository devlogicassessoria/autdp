<?php

namespace App\Domain\Prazos;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Normaliza datas (sem hora) para DateTimeImmutable à meia-noite.
 */
final class Data
{
    public static function de(DateTimeInterface|string $data): DateTimeImmutable
    {
        if ($data instanceof DateTimeInterface) {
            return new DateTimeImmutable($data->format('Y-m-d'));
        }

        $texto = substr(trim($data), 0, 10);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $texto);
        // Recusa datas inexistentes (ex. 2026-02-30), que o PHP "rolaria" para o mês seguinte.
        if ($d === false || $d->format('Y-m-d') !== $texto) {
            throw new InvalidArgumentException("Data inválida: {$data}");
        }

        return $d;
    }

    /** Competência como 1º dia do mês. Aceita "AAAA-MM" ou "AAAA-MM-DD". */
    public static function competencia(DateTimeInterface|string $competencia): DateTimeImmutable
    {
        if (is_string($competencia) && preg_match('/^\d{4}-\d{2}$/', trim($competencia))) {
            $competencia = trim($competencia).'-01';
        }

        return self::de($competencia)->modify('first day of this month');
    }
}
