<?php

namespace App\Domain\Acessorias;

final readonly class ResultadoConferencia
{
    public function __construct(
        /** Uma das constantes de SituacaoConferencia. */
        public string $situacao,
        /** @var list<string> constantes de AlertaConferencia */
        public array $alertas = [],
        /** @var list<string> constantes de MotivoVerificar (só quando situação = verificar) */
        public array $motivos = [],
    ) {}

    public function rotulo(): string
    {
        return SituacaoConferencia::rotulo($this->situacao);
    }

    public function temAlerta(string $alerta): bool
    {
        return in_array($alerta, $this->alertas, true);
    }
}
