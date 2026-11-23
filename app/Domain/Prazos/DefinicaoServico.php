<?php

namespace App\Domain\Prazos;

/**
 * O que a calculadora precisa saber de um serviço (espelho de dp.servicos, sem Eloquent).
 */
final readonly class DefinicaoServico
{
    /**
     * @param  array<string, mixed>  $regraPrazo  JSON de dp.servicos.regra_prazo
     * @param  list<string>  $tiposAplicaveis
     */
    public function __construct(
        public string $codigo,
        public array $regraPrazo,
        public array $tiposAplicaveis,
        public ?int $mesCompetencia = null,
    ) {}

    public function aplicavel(string $tipoFolha, int $mesDaCompetencia): bool
    {
        if (! in_array($tipoFolha, $this->tiposAplicaveis, true)) {
            return false;
        }

        return $this->mesCompetencia === null || $this->mesCompetencia === $mesDaCompetencia;
    }
}
