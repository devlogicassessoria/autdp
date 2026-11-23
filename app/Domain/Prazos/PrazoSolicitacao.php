<?php

namespace App\Domain\Prazos;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Prazo das solicitações por demanda (docs/regras-negocio.md §5):
 * 1º dia útil APÓS o recebimento, ou após a data em que a documentação ficou completa.
 */
final readonly class PrazoSolicitacao
{
    public function __construct(private CalendarioUtil $calendario) {}

    /**
     * @return DateTimeImmutable|null null enquanto a documentação está incompleta
     */
    public function prazo(
        DateTimeInterface|string $recebidaEm,
        bool $documentacaoCompleta = true,
        DateTimeInterface|string|null $documentacaoCompletaEm = null,
    ): ?DateTimeImmutable {
        if ($documentacaoCompletaEm !== null) {
            return $this->calendario->proximoDiaUtil($documentacaoCompletaEm);
        }

        return $documentacaoCompleta ? $this->calendario->proximoDiaUtil($recebidaEm) : null;
    }
}
