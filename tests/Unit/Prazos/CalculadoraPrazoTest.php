<?php

use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Domain\Prazos\PrazoSolicitacao;

function calculadora(array $feriadosExtras = []): CalculadoraPrazo
{
    return new CalculadoraPrazo(new CalendarioUtil([...feriadosDaCarga(), ...$feriadosExtras]));
}

it('calcula o prazo de referência', function (string $competencia, string $servico, string $tipo, ?string $esperado) {
    $prazo = calculadora()->prazo(catalogoDaCarga()[$servico], $competencia, $tipo);

    expect($prazo?->efetivo->format('Y-m-d'))->toBe($esperado);
})->with('prazos_referencia');

it('lê os 9 serviços do catálogo da carga', function () {
    expect(array_keys(catalogoDaCarga()))->toBe(['folha', 'fgts', 'inss', 'dctf', 'd13a', 'f13a', 'd13b', 'i13b', 'f13b']);
});

it('guarda a data base e a efetiva separadas', function () {
    $prazo = calculadora()->prazo(catalogoDaCarga()['dctf'], '2026-11', 'fixa');

    expect($prazo->base->format('Y-m-d'))->toBe('2026-12-20')
        ->and($prazo->efetivo->format('Y-m-d'))->toBe('2026-12-21');
});

it('regra de n-ésimo dia útil não passa por ajuste (base = efetivo)', function () {
    $prazo = calculadora()->prazo(catalogoDaCarga()['folha'], '2026-12', 'variavel');

    expect($prazo->base)->toEqual($prazo->efetivo);
});

it('folha fixa de fevereiro usa o último dia do mês como base', function () {
    $prazo = calculadora()->prazo(catalogoDaCarga()['folha'], '2027-02', 'fixa');

    expect($prazo->base->format('Y-m-d'))->toBe('2027-02-28')
        ->and($prazo->efetivo->format('Y-m-d'))->toBe('2027-03-01');
});

it('feriado incluído na tabela altera o prazo', function () {
    $fgts = catalogoDaCarga()['fgts'];
    $folha = catalogoDaCarga()['folha'];

    // Sem o feriado: 14/12/2026 (segunda). Com feriado em 14/12: 15/12.
    expect(calculadora()->prazo($fgts, '2026-11', 'variavel')->efetivo->format('Y-m-d'))->toBe('2026-12-14')
        ->and(calculadora(['2026-12-14'])->prazo($fgts, '2026-11', 'variavel')->efetivo->format('Y-m-d'))->toBe('2026-12-15');

    // 3º dia útil de dezembro/2026 passa de 03/12 para 04/12 com feriado em 01/12.
    expect(calculadora(['2026-12-01'])->prazo($folha, '2026-11', 'variavel')->efetivo->format('Y-m-d'))->toBe('2026-12-04');
});

it('aceita competência como data do 1º dia ou qualquer dia do mês', function () {
    $fgts = catalogoDaCarga()['fgts'];

    expect(calculadora()->prazo($fgts, '2026-11-01', 'fixa')->efetivo->format('Y-m-d'))->toBe('2026-12-14')
        ->and(calculadora()->prazo($fgts, new DateTimeImmutable('2026-11-17'), 'fixa')->efetivo->format('Y-m-d'))->toBe('2026-12-14');
});

it('calcula o prazo de solicitações por demanda', function (string $recebida, bool $completa, ?string $completaEm, ?string $esperado) {
    $prazo = (new PrazoSolicitacao(new CalendarioUtil(feriadosDaCarga())))->prazo($recebida, $completa, $completaEm);

    expect($prazo?->format('Y-m-d'))->toBe($esperado);
})->with('prazos_solicitacao');
