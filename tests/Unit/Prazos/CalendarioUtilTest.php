<?php

use App\Domain\Prazos\CalendarioUtil;

beforeEach(function () {
    $this->cal = new CalendarioUtil(['2026-11-20', '2026-12-25', '2027-01-01']);
});

it('sábado, domingo e feriado não são dias úteis', function (string $data, bool $util) {
    expect($this->cal->isDiaUtil($data))->toBe($util);
})->with([
    'sexta comum' => ['2026-11-27', true],
    'sábado' => ['2026-11-28', false],
    'domingo' => ['2026-11-29', false],
    'feriado em dia de semana' => ['2026-11-20', false],
    'segunda' => ['2026-11-23', true],
]);

it('ajusta para o próximo dia útil só quando necessário', function () {
    expect($this->cal->ajustarParaDiaUtil('2026-11-23')->format('Y-m-d'))->toBe('2026-11-23')
        ->and($this->cal->ajustarParaDiaUtil('2026-11-20')->format('Y-m-d'))->toBe('2026-11-23')
        ->and($this->cal->ajustarParaDiaUtil('2026-12-25')->format('Y-m-d'))->toBe('2026-12-28');
});

it('próximo dia útil é sempre depois da data', function () {
    expect($this->cal->proximoDiaUtil('2026-11-23')->format('Y-m-d'))->toBe('2026-11-24')
        ->and($this->cal->proximoDiaUtil('2026-11-19')->format('Y-m-d'))->toBe('2026-11-23');
});

it('n-ésimo dia útil pula o 1º de janeiro e o fim de semana', function () {
    expect($this->cal->enesimoDiaUtil(2027, 1, 1)->format('Y-m-d'))->toBe('2027-01-04')
        ->and($this->cal->enesimoDiaUtil(2027, 1, 3)->format('Y-m-d'))->toBe('2027-01-06')
        ->and($this->cal->enesimoDiaUtil(2026, 12, 1)->format('Y-m-d'))->toBe('2026-12-01');
});

it('recusa n-ésimo dia útil fora do mês', function () {
    $this->cal->enesimoDiaUtil(2026, 12, 30);
})->throws(InvalidArgumentException::class);

it('recusa data inexistente em vez de rolar para o mês seguinte', function () {
    $this->cal->isDiaUtil('2026-02-30');
})->throws(InvalidArgumentException::class, 'Data inválida');
