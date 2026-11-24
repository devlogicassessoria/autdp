<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

/**
 * Uma linha de acessorias_entregas (fotografia do Acessórias). Prazos daqui são só informativos (§6c).
 */
final readonly class EntregaFotografia
{
    public function __construct(
        public string $obrigacao,
        public string $statusAcs,
        public ?DateTimeImmutable $prazoTecnico,
        public ?DateTimeImmutable $atrasoAPartir,
        public ?DateTimeImmutable $enviadoEm,
        public ?Carbon $finalizadoEm,
        public bool $guiaLida,
    ) {}

    public static function daLinha(object $linha): self
    {
        return new self(
            (string) $linha->obrigacao,
            (string) $linha->status_acs,
            $linha->prazo_tecnico === null ? null : Data::de((string) $linha->prazo_tecnico),
            $linha->atraso_a_partir === null ? null : Data::de((string) $linha->atraso_a_partir),
            $linha->enviado_em === null ? null : Data::de((string) $linha->enviado_em),
            $linha->finalizado_em === null ? null : Carbon::parse((string) $linha->finalizado_em),
            (bool) $linha->guia_lida,
        );
    }

    public function paraClassificador(): EntregaConferida
    {
        return new EntregaConferida($this->statusAcs, $this->enviadoEm, $this->guiaLida);
    }
}
