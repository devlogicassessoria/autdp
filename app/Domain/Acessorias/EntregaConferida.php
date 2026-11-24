<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Uma entrega do Acessórias já mapeada para o serviço (§6c). Prazos do Acessórias
 * não entram aqui: são só colunas informativas e não geram situação.
 */
final readonly class EntregaConferida
{
    public ?DateTimeImmutable $enviadoEm;

    public function __construct(
        /** Status cru do Acessórias (ex. "Ent. PzTéc", "Atrasada!"). */
        public string $statusAcs,
        DateTimeInterface|string|null $enviadoEm = null,
        public bool $guiaLida = false,
    ) {
        $this->enviadoEm = $enviadoEm === null ? null : Data::de($enviadoEm);
    }
}
