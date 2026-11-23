<?php

namespace App\Domain\Prazos;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Interpreta o JSON de dp.servicos.regra_prazo:
 *   {"tipo":"dia_fixo","dia":N,"mes":"competencia|seguinte"}
 *   {"tipo":"dia_util","n":N,"mes":"seguinte"}
 *   {"tipo":"data_anual","dia":D,"mes":M,"ano":"competencia|seguinte"}
 *   {"por_tipo_folha":{"<tipo>": <regra>, ...}}
 */
final readonly class RegraPrazo
{
    /**
     * @param  array<string, mixed>  $regra  regra simples (já resolvida por tipo de folha)
     */
    private function __construct(private array $regra) {}

    /**
     * @param  array<string, mixed>  $json
     * @return self|null null se a regra não prevê o tipo de folha
     */
    public static function para(array $json, string $tipoFolha): ?self
    {
        if (isset($json['por_tipo_folha'])) {
            $sub = $json['por_tipo_folha'][$tipoFolha] ?? null;

            return $sub === null ? null : new self($sub);
        }

        return new self($json);
    }

    /** "dia_util" já resulta em dia útil; as demais passam pelo ajuste. */
    public function jaEhDiaUtil(): bool
    {
        return $this->regra['tipo'] === 'dia_util';
    }

    public function dataBase(DateTimeImmutable $competencia, CalendarioUtil $calendario): DateTimeImmutable
    {
        $mesBase = fn (string $qual) => match ($qual) {
            'competencia' => $competencia,
            'seguinte' => $competencia->modify('first day of next month'),
            default => throw new InvalidArgumentException("Valor de \"mes\" inválido: {$qual}"),
        };

        return match ($this->regra['tipo'] ?? null) {
            'dia_fixo' => $this->diaOuUltimo($mesBase($this->regra['mes']), (int) $this->regra['dia']),
            'dia_util' => (function () use ($mesBase, $calendario) {
                $mes = $mesBase($this->regra['mes']);

                return $calendario->enesimoDiaUtil((int) $mes->format('Y'), (int) $mes->format('n'), (int) $this->regra['n']);
            })(),
            'data_anual' => (function () use ($competencia) {
                $ano = (int) $competencia->format('Y') + match ($this->regra['ano']) {
                    'competencia' => 0,
                    'seguinte' => 1,
                    default => throw new InvalidArgumentException("Valor de \"ano\" inválido: {$this->regra['ano']}"),
                };

                return $this->diaOuUltimo(new DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $this->regra['mes'])), (int) $this->regra['dia']);
            })(),
            default => throw new InvalidArgumentException('Tipo de regra de prazo desconhecido: '.json_encode($this->regra)),
        };
    }

    /** Dia N do mês; se o mês não tem o dia N, o último dia do mês. */
    private function diaOuUltimo(DateTimeImmutable $primeiroDoMes, int $dia): DateTimeImmutable
    {
        $ultimo = (int) $primeiroDoMes->format('t');

        return $primeiroDoMes->setDate((int) $primeiroDoMes->format('Y'), (int) $primeiroDoMes->format('n'), min($dia, $ultimo));
    }
}
