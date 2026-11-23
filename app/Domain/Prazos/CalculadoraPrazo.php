<?php

namespace App\Domain\Prazos;

use DateTimeInterface;

/**
 * Prazo de um serviço recorrente para uma empresa (tipo de folha) numa competência.
 * Regras: docs/regras-negocio.md §1 e §2.
 */
final readonly class CalculadoraPrazo
{
    public function __construct(private CalendarioUtil $calendario) {}

    /**
     * @return PrazoCalculado|null null quando o serviço não se aplica (tipo de folha ou mês)
     */
    public function prazo(DefinicaoServico $servico, DateTimeInterface|string $competencia, string $tipoFolha): ?PrazoCalculado
    {
        $competencia = Data::competencia($competencia);

        if (! $servico->aplicavel($tipoFolha, (int) $competencia->format('n'))) {
            return null;
        }

        $regra = RegraPrazo::para($servico->regraPrazo, $tipoFolha);
        if ($regra === null) {
            return null;
        }

        $base = $regra->dataBase($competencia, $this->calendario);
        $efetivo = $regra->jaEhDiaUtil() ? $base : $this->calendario->ajustarParaDiaUtil($base);

        return new PrazoCalculado($base, $efetivo);
    }
}
