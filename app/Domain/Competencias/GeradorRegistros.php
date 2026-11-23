<?php

namespace App\Domain\Competencias;

use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Models\Competencia;
use App\Models\Feriado;
use App\Models\Servico;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cria os dp.registros (empresa × serviço) e as dp.registro_etapas de uma competência.
 * Regras: docs/regras-negocio.md §2, §4 e §6; skill abrir-fechar-competencia.
 */
class GeradorRegistros
{
    private const LOTE = 500;

    /**
     * Empresas elegíveis: ativas, já iniciadas e ainda não saídas na competência.
     */
    public static function empresasElegiveis(string $referencia): Builder
    {
        return DB::table('dp.empresas')
            ->where('ativo', true)
            ->where('inicio_competencia', '<=', $referencia)
            ->where(fn (Builder $q) => $q->whereNull('saida_competencia')->orWhere('saida_competencia', '>=', $referencia));
    }

    /**
     * Serviços que existem no mês da competência (mensais + anuais daquele mês), na ordem do catálogo.
     *
     * @return Collection<int, Servico>
     */
    public static function servicosDaCompetencia(int $mes): Collection
    {
        return Servico::query()
            ->where(fn ($q) => $q->whereNull('mes_competencia')->orWhere('mes_competencia', $mes))
            ->orderBy('ordem')
            ->get();
    }

    /**
     * Gera os registros das empresas elegíveis que ainda não têm registros na competência.
     * Com $empresaIds, limita a essas empresas (empresa incluída com competência aberta).
     *
     * @param  list<int>|null  $empresaIds
     * @return array{empresas: int, registros: int, aplicaveis: int, nao_aplicaveis: int, etapas: int}
     */
    public function gerar(Competencia $competencia, ?array $empresaIds = null): array
    {
        $referencia = $competencia->referencia->format('Y-m-d');
        $servicos = self::servicosDaCompetencia((int) $competencia->referencia->format('n'));
        $calculadora = new CalculadoraPrazo(new CalendarioUtil(Feriado::datas()));

        $empresas = self::empresasElegiveis($referencia)
            ->when($empresaIds !== null, fn (Builder $q) => $q->whereIn('id', $empresaIds))
            ->whereNotExists(fn (Builder $q) => $q->from('dp.registros as r')
                ->whereColumn('r.empresa_id', 'dp.empresas.id')
                ->where('r.competencia_id', $competencia->id))
            ->orderBy('id')
            ->get(['id', 'tipo_folha', 'analista_id']);

        $excecoes = DB::table('dp.empresa_servico_excecoes')
            ->whereIn('empresa_id', $empresas->pluck('id'))
            ->get()
            ->mapWithKeys(fn ($e) => ["{$e->empresa_id}|{$e->servico_codigo}" => true]);

        $totais = ['empresas' => $empresas->count(), 'registros' => 0, 'aplicaveis' => 0, 'nao_aplicaveis' => 0, 'etapas' => 0];
        $linhas = [];
        $agora = now();

        foreach ($empresas as $empresa) {
            foreach ($servicos as $servico) {
                $prazo = isset($excecoes["{$empresa->id}|{$servico->codigo}"])
                    ? null
                    : $calculadora->prazo($servico->definicao(), $referencia, $empresa->tipo_folha);

                $linhas[] = [
                    'competencia_id' => $competencia->id,
                    'empresa_id' => $empresa->id,
                    'servico_codigo' => $servico->codigo,
                    'tipo_folha' => $empresa->tipo_folha,
                    'status' => $prazo === null ? 'nao_aplicavel' : 'pendente',
                    'prazo_base' => $prazo?->base->format('Y-m-d'),
                    'prazo' => $prazo?->efetivo->format('Y-m-d'),
                    'responsavel_id' => $empresa->analista_id,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ];
                $prazo === null ? $totais['nao_aplicaveis']++ : $totais['aplicaveis']++;
            }
        }

        foreach (array_chunk($linhas, self::LOTE) as $lote) {
            DB::table('dp.registros')->insert($lote);
        }
        $totais['registros'] = count($linhas);

        if ($empresas->isNotEmpty()) {
            $totais['etapas'] = $this->criarEtapas($competencia->id, $empresas->pluck('id')->all());
        }

        return $totais;
    }

    /**
     * Etapas conforme o tipo de folha congelado no registro: as específicas do tipo substituem as gerais.
     */
    private const SQL_ETAPAS = <<<'SQL'
        INSERT INTO dp.registro_etapas (registro_id, etapa_id)
        SELECT r.id, se.id
        FROM dp.registros r
        JOIN dp.servico_etapas se ON se.servico_codigo = r.servico_codigo
        WHERE (
                se.tipo_folha = r.tipo_folha
             OR (se.tipo_folha IS NULL AND NOT EXISTS (
                    SELECT 1 FROM dp.servico_etapas esp
                    WHERE esp.servico_codigo = r.servico_codigo AND esp.tipo_folha = r.tipo_folha))
          )
        SQL;

    /**
     * Cria as etapas de um registro que está passando a ser aplicável (gerência desfez "não aplicável"),
     * ainda antes de o novo status ser gravado. Etapas já existentes são mantidas.
     */
    public function criarEtapasDoRegistro(int $registroId): int
    {
        return DB::affectingStatement(self::SQL_ETAPAS.' AND r.id = ? ON CONFLICT DO NOTHING', [$registroId]);
    }

    /**
     * Registros não aplicáveis não recebem etapas.
     *
     * @param  list<int>  $empresaIds
     */
    private function criarEtapas(int $competenciaId, array $empresaIds): int
    {
        $total = 0;
        foreach (array_chunk($empresaIds, self::LOTE) as $lote) {
            $total += DB::affectingStatement(
                self::SQL_ETAPAS." AND r.status <> 'nao_aplicavel' AND r.competencia_id = ? AND r.empresa_id = ANY (?::bigint[]) ON CONFLICT DO NOTHING",
                [$competenciaId, '{'.implode(',', $lote).'}'],
            );
        }

        return $total;
    }
}
