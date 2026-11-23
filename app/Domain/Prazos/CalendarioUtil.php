<?php

namespace App\Domain\Prazos;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Dias úteis: segunda a sexta, exceto as datas de dp.feriados (injetadas).
 * Classe pura — sem Eloquent, facades ou "hoje".
 */
final class CalendarioUtil
{
    /** @var array<string, true> */
    private array $feriados = [];

    /**
     * @param  iterable<string|DateTimeInterface>  $feriados  datas Y-m-d
     */
    public function __construct(iterable $feriados = [])
    {
        foreach ($feriados as $f) {
            $this->feriados[Data::de($f)->format('Y-m-d')] = true;
        }
    }

    public function isDiaUtil(DateTimeInterface|string $data): bool
    {
        $d = Data::de($data);

        return (int) $d->format('N') <= 5 && ! isset($this->feriados[$d->format('Y-m-d')]);
    }

    /** A própria data, se útil; senão o próximo dia útil. */
    public function ajustarParaDiaUtil(DateTimeInterface|string $data): DateTimeImmutable
    {
        $d = Data::de($data);

        return $this->isDiaUtil($d) ? $d : $this->proximoDiaUtil($d);
    }

    /** Primeiro dia útil estritamente depois da data. */
    public function proximoDiaUtil(DateTimeInterface|string $data): DateTimeImmutable
    {
        $d = Data::de($data);
        do {
            $d = $d->modify('+1 day');
        } while (! $this->isDiaUtil($d));

        return $d;
    }

    /** N-ésimo dia útil do mês (n >= 1). */
    public function enesimoDiaUtil(int $ano, int $mes, int $n): DateTimeImmutable
    {
        if ($n < 1) {
            throw new InvalidArgumentException('n deve ser >= 1');
        }

        $d = new DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes));
        $contador = $this->isDiaUtil($d) ? 1 : 0;
        while ($contador < $n) {
            $d = $this->proximoDiaUtil($d);
            $contador++;
        }

        if ((int) $d->format('n') !== $mes) {
            throw new InvalidArgumentException("O mês {$mes}/{$ano} não tem {$n} dias úteis.");
        }

        return $d;
    }
}
