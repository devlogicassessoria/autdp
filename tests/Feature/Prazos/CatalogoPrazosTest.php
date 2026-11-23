<?php

use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Models\Feriado;
use App\Models\Servico;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
});

it('carrega 9 serviços, 43 etapas e 30 feriados', function () {
    expect(Servico::count())->toBe(9)
        ->and(DB::table('dp.servico_etapas')->count())->toBe(43)
        ->and(Feriado::count())->toBe(30);
});

it('cada serviço tem exatamente uma etapa de entrega por variação de tipo de folha', function () {
    $semEntrega = DB::table('dp.servico_etapas')
        ->selectRaw('servico_codigo, tipo_folha, count(*) filter (where indica_entrega) as entregas')
        ->groupBy('servico_codigo', 'tipo_folha')
        ->havingRaw('count(*) filter (where indica_entrega) <> 1')
        ->get();

    expect($semEntrega)->toBeEmpty();
});

it('o catálogo gravado no banco produz os prazos de referência', function (string $competencia, string $servico, string $tipo, ?string $esperado) {
    $calculadora = new CalculadoraPrazo(new CalendarioUtil(Feriado::datas()));

    $prazo = $calculadora->prazo(Servico::findOrFail($servico)->definicao(), $competencia, $tipo);

    expect($prazo?->efetivo->format('Y-m-d'))->toBe($esperado);
})->with('prazos_referencia');

it('seeders não duplicam quando rodados de novo', function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);

    expect(Servico::count())->toBe(9)->and(Feriado::count())->toBe(30);
});
