<?php

namespace App\Domain\Competencias;

use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Domain\Prazos\Situacao;
use App\Models\Competencia;
use App\Models\Feriado;
use App\Models\Historico;
use App\Models\Servico;
use Illuminate\Support\Facades\DB;

/**
 * Depois de mudança nos feriados: recalcula prazo_base/prazo dos registros não finalizados
 * das competências ABERTAS. Competência fechada nunca é recalculada.
 */
class RecalcularPrazos
{
    /**
     * @return array<string, int> rótulo da competência → registros com prazo alterado
     */
    public function executar(?int $usuarioId = null): array
    {
        $calculadora = new CalculadoraPrazo(new CalendarioUtil(Feriado::datas()));
        $servicos = Servico::all()->keyBy('codigo');
        $resultado = [];

        DB::transaction(function () use ($calculadora, $servicos, $usuarioId, &$resultado) {
            $abertas = Competencia::query()->where('status', Competencia::ABERTA)->orderBy('referencia')->lockForUpdate()->get();

            foreach ($abertas as $competencia) {
                $ref = $competencia->referencia->format('Y-m-d');
                // Usa o tipo de folha congelado na abertura, não o cadastro atual.
                $registros = DB::table('dp.registros as r')
                    ->where('r.competencia_id', $competencia->id)
                    ->whereNotIn('r.status', Situacao::STATUS_FINAIS)
                    ->get(['r.id', 'r.servico_codigo', 'r.prazo_base', 'r.prazo', 'r.tipo_folha']);

                $alterados = 0;
                foreach ($registros as $r) {
                    $prazo = $calculadora->prazo($servicos[$r->servico_codigo]->definicao(), $ref, $r->tipo_folha);
                    if ($prazo === null) {
                        continue; // regra deixou de prever o tipo: mantém o prazo gravado
                    }
                    $base = $prazo->base->format('Y-m-d');
                    $efetivo = $prazo->efetivo->format('Y-m-d');
                    if ($base !== $r->prazo_base || $efetivo !== $r->prazo) {
                        DB::table('dp.registros')->where('id', $r->id)
                            ->update(['prazo_base' => $base, 'prazo' => $efetivo, 'updated_at' => now()]);
                        $alterados++;
                    }
                }

                if ($alterados > 0) {
                    Historico::registrar('competencia', $competencia->id, 'recalculo_prazos', null, ['registros_alterados' => $alterados], $usuarioId);
                }
                $resultado[$competencia->rotulo()] = $alterados;
            }
        });

        return $resultado;
    }
}
