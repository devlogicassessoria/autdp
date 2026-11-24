<?php

namespace App\Domain\Competencias;

use App\Models\Competencia;
use App\Services\Carteira\ImportadorCarteira;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * O que a tela mostra antes de abrir: quantas empresas entram, quem entrou e quem saiu
 * em relação à competência anterior e quantas estão marcadas para revisar.
 */
final readonly class PreviaAbertura
{
    /**
     * @param  list<string>  $entraram  "código — razão social"
     * @param  list<string>  $sairam
     * @param  list<string>  $revisar  "código — razão social: motivo"
     * @param  list<string>  $servicos  nomes curtos dos serviços da competência
     * @param  list<string>  $semTipoFolha  elegíveis com tipo de folha vazio na importação (bloqueiam a abertura)
     */
    public function __construct(
        public CarbonImmutable $referencia,
        public ?CarbonImmutable $anterior,
        public int $empresas,
        public int $registrosPrevistos,
        public array $servicos,
        public array $entraram,
        public array $sairam,
        public array $revisar,
        public array $semTipoFolha = [],
    ) {}

    /** Dias da "última semana do mês": a competência seguinte libera nos últimos 7 dias do mês. */
    public const DIAS_ULTIMA_SEMANA = 7;

    /**
     * Até onde se pode abrir (decisão do DP em 24/11/2026): o mês corrente e, a partir do início da
     * última semana do mês (últimos 7 dias), também o mês seguinte.
     */
    public static function podeAbrirAte(?string $hoje = null): CarbonImmutable
    {
        $dia = CarbonImmutable::parse($hoje ?? now()->toDateString())->startOfDay();
        $mes = $dia->startOfMonth();

        return $dia->greaterThanOrEqualTo(self::liberadaEm($mes->addMonthNoOverflow())) ? $mes->addMonthNoOverflow() : $mes;
    }

    /** Primeiro dia em que a competência pode ser aberta: início da última semana do mês anterior. */
    public static function liberadaEm(CarbonImmutable $referencia): CarbonImmutable
    {
        return $referencia->startOfMonth()->subDays(self::DIAS_ULTIMA_SEMANA)->startOfDay();
    }

    public function bloqueada(): bool
    {
        return $this->semTipoFolha !== [];
    }

    /**
     * Próxima competência a abrir: a seguinte à última, ou o mês de hoje se for a primeira.
     */
    public static function proximaReferencia(?string $hoje = null): CarbonImmutable
    {
        $ultima = Competencia::query()->max('referencia');

        return $ultima !== null
            ? CarbonImmutable::parse($ultima)->addMonthNoOverflow()->startOfMonth()
            : CarbonImmutable::parse($hoje ?? now()->toDateString())->startOfMonth();
    }

    public static function para(CarbonImmutable $referencia): self
    {
        $ref = $referencia->format('Y-m-d');
        $rotulo = fn ($e) => "{$e->codigo} — {$e->razao_social}";

        $elegiveis = GeradorRegistros::empresasElegiveis($ref)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'razao_social', 'revisar']);

        $anterior = Competencia::query()->where('referencia', '<', $ref)->orderByDesc('referencia')->first();
        $naAnterior = $anterior === null ? collect() : DB::table('empresas')
            ->whereIn('id', DB::table('registros')->select('empresa_id')->where('competencia_id', $anterior->id))
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'razao_social']);

        $servicos = GeradorRegistros::servicosDaCompetencia((int) $referencia->format('n'));

        return new self(
            referencia: $referencia,
            anterior: $anterior?->referencia?->toImmutable(),
            empresas: $elegiveis->count(),
            registrosPrevistos: $elegiveis->count() * $servicos->count(),
            servicos: $servicos->pluck('nome_curto')->all(),
            entraram: $anterior === null ? [] : $elegiveis->whereNotIn('id', $naAnterior->pluck('id'))->map($rotulo)->values()->all(),
            sairam: $naAnterior->whereNotIn('id', $elegiveis->pluck('id'))->map($rotulo)->values()->all(),
            revisar: $elegiveis->filter(fn ($e) => trim((string) $e->revisar) !== '')
                ->map(fn ($e) => $rotulo($e).': '.$e->revisar)->values()->all(),
            semTipoFolha: $elegiveis->filter(fn ($e) => str_contains((string) $e->revisar, ImportadorCarteira::MOTIVO_TIPO_VAZIO))
                ->map($rotulo)->values()->all(),
        );
    }
}
