<?php

namespace App\Domain\Cronograma;

use App\Domain\Prazos\CalendarioUtil;
use App\Domain\Prazos\Situacao;
use App\Domain\Rotinas\Indicadores;
use App\Models\Competencia;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cronograma de prazos de uma competência: para cada data de prazo e obrigação, quantas atividades
 * estão previstas (aplicáveis), concluídas e em aberto. Meses: do mês da competência até o do último prazo.
 *
 * Cor (como no protótipo): "ok" sem nada em aberto; "atraso" prazo vencido com algo em aberto; senão "aberto".
 * Previstas = aplicáveis não suspensas; suspensas aparecem à parte (não contam como abertas nem concluídas).
 */
class CronogramaCompetencia
{
    /**
     * @param  array<string, string>  $feriados  data Y-m-d → descrição
     */
    public function __construct(
        private string $hoje,
        private array $feriados,
        private string $responsavel = '',
    ) {}

    /**
     * @return list<object{prazo: string, servico_codigo: string, nome: string, nome_curto: string, previstas: int, suspensas: int, concluidas: int, abertas: int, estado: string}>
     */
    public function prazos(Competencia $competencia): array
    {
        $finais = Situacao::STATUS_FINAIS;

        $linhas = Indicadores::filtrarResponsavel(DB::table('dp.registros as r'), $this->responsavel)
            ->join('dp.servicos as s', 's.codigo', '=', 'r.servico_codigo')
            ->where('r.competencia_id', $competencia->id)
            ->whereIn('r.status', array_values(array_diff(Situacao::STATUS, ['nao_aplicavel'])))
            ->whereNotNull('r.prazo')
            ->groupBy('r.prazo', 'r.servico_codigo', 's.nome', 's.nome_curto', 's.ordem')
            ->orderBy('r.prazo')->orderBy('s.ordem')
            ->selectRaw("r.prazo::text AS prazo, r.servico_codigo, s.nome, s.nome_curto,
                count(*) FILTER (WHERE r.status <> 'suspensa')::int AS previstas,
                count(*) FILTER (WHERE r.status = 'suspensa')::int AS suspensas,
                count(*) FILTER (WHERE r.status = 'concluida')::int AS concluidas,
                count(*) FILTER (WHERE r.status NOT IN ('".implode("','", $finais)."'))::int AS abertas")
            ->get();

        return $linhas->map(function ($l) {
            $l->estado = match (true) {
                $l->abertas === 0 => 'ok',
                $l->prazo < $this->hoje => 'atraso',
                default => 'aberto',
            };

            return $l;
        })->all();
    }

    /**
     * Calendários mensais (semanas de domingo a sábado) com os prazos de cada dia.
     *
     * @param  list<object>  $prazos  resultado de prazos()
     * @return list<array{rotulo: string, semanas: list<list<array<string, mixed>|null>>}>
     */
    public function meses(Competencia $competencia, array $prazos): array
    {
        $calendario = new CalendarioUtil(array_keys($this->feriados));
        $porDia = [];
        foreach ($prazos as $p) {
            $porDia[$p->prazo][] = $p;
        }

        $inicio = DateTimeImmutable::createFromInterface($competencia->referencia)->modify('first day of this month')->setTime(0, 0);
        $ultimo = $prazos === [] ? $inicio : new DateTimeImmutable(max(array_column($prazos, 'prazo')));
        $fim = $ultimo->modify('first day of this month');

        $nomes = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $meses = [];
        for ($mes = $inicio; $mes <= $fim; $mes = $mes->modify('+1 month')) {
            $semana = array_fill(0, (int) $mes->format('w'), null);   // dias vazios antes do dia 1
            $semanas = [];
            for ($d = $mes; $d->format('m') === $mes->format('m'); $d = $d->modify('+1 day')) {
                $data = $d->format('Y-m-d');
                $semana[] = [
                    'data' => $data,
                    'dia' => (int) $d->format('j'),
                    'util' => $calendario->isDiaUtil($d),
                    'feriado' => $this->feriados[$data] ?? null,
                    'hoje' => $data === $this->hoje,
                    'prazos' => $porDia[$data] ?? [],
                ];
                if (count($semana) === 7) {
                    $semanas[] = $semana;
                    $semana = [];
                }
            }
            if ($semana !== []) {
                $semanas[] = array_pad($semana, 7, null);
            }
            $meses[] = ['rotulo' => $nomes[(int) $mes->format('n')].'/'.$mes->format('Y'), 'semanas' => $semanas];
        }

        return $meses;
    }
}
