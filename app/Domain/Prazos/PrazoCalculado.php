<?php

namespace App\Domain\Prazos;

use DateTimeImmutable;

final readonly class PrazoCalculado
{
    public function __construct(
        /** Data pela regra, antes do ajuste (dp.registros.prazo_base). */
        public DateTimeImmutable $base,
        /** Data efetiva, já em dia útil (dp.registros.prazo). */
        public DateTimeImmutable $efetivo,
    ) {}
}
