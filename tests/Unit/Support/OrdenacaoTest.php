<?php

use App\Support\Ordenacao;

function ordenacaoTeste(): Ordenacao
{
    return new Ordenacao([
        'codigo' => 'e.codigo',
        'prazo' => 'r.prazo',
        'situacao' => ['CASE WHEN r.prazo < ? THEN 1 END', ['2026-12-02']],
    ], ['e.id']);
}

it('lê e saneia o valor da URL', function (?string $url, string $esperado) {
    expect(ordenacaoTeste()->sanear($url))->toBe($esperado);
})->with([
    'vazio' => ['', ''],
    'nulo' => [null, ''],
    'crescente' => ['prazo', 'prazo'],
    'decrescente' => ['-prazo', '-prazo'],
    'espaços' => [' -codigo ', '-codigo'],
    'desconhecida' => ['e.id', ''],
    'dois sinais' => ['--prazo', ''],
    'injeção' => ['prazo; drop table x', ''],
]);

it('clicar alterna maior→menor, menor→maior e volta à padrão', function () {
    $o = ordenacaoTeste();
    expect($o->proxima('', 'prazo'))->toBe('-prazo')
        ->and($o->proxima('-prazo', 'prazo'))->toBe('prazo')
        ->and($o->proxima('prazo', 'prazo'))->toBe('')
        ->and($o->proxima('prazo', 'codigo'))->toBe('-codigo')
        ->and($o->proxima('-prazo', 'inexistente'))->toBe('-prazo')
        ->and($o->proxima('lixo', 'inexistente'))->toBe('');
});

it('aria-sort por coluna', function () {
    $o = ordenacaoTeste();
    expect($o->ariaSort('-prazo', 'prazo'))->toBe('descending')
        ->and($o->ariaSort('prazo', 'prazo'))->toBe('ascending')
        ->and($o->ariaSort('prazo', 'codigo'))->toBe('none')
        ->and($o->ariaSort('', 'prazo'))->toBe('none');
});

it('ordena listas fechadas pelo rótulo da tela', function () {
    [$sql, $bindings] = Ordenacao::porRotulo('e.tipo', ['variavel' => 'Folha com variáveis', 'fixa' => 'Folha fixa', 'domestica' => 'Doméstica']);
    expect($sql)->toBe('CASE (e.tipo)::text WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 END')
        ->and($bindings)->toBe(['domestica', 'variavel', 'fixa']);
});
