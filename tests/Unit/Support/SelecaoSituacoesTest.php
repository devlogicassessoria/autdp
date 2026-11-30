<?php

use App\Support\SelecaoSituacoes;

const VALIDAS_TESTE = ['em_atraso', 'pendente', 'revisao_interna', 'concluida'];

it('lê a lista da URL: vírgula, valor único (link antigo), inválidos e repetidos descartados, na ordem das válidas', function (?string $url, array $esperado) {
    expect(SelecaoSituacoes::ler($url, VALIDAS_TESTE))->toBe($esperado);
})->with([
    'vazio' => ['', []],
    'nulo' => [null, []],
    'link antigo' => ['em_atraso', ['em_atraso']],
    'duas' => ['revisao_interna,em_atraso', ['em_atraso', 'revisao_interna']],
    'espaços' => [' pendente , concluida ', ['pendente', 'concluida']],
    'repetidas' => ['pendente,pendente', ['pendente']],
    'inválidas' => ["x' or 1=1,pendente,,qualquer", ['pendente']],
    'só inválidas' => ['qualquer', []],
]);

it('alterna: acrescenta, retira e ignora situação inválida', function () {
    expect(SelecaoSituacoes::alternar('', 'pendente', VALIDAS_TESTE))->toBe('pendente')
        ->and(SelecaoSituacoes::alternar('pendente', 'em_atraso', VALIDAS_TESTE))->toBe('em_atraso,pendente')
        ->and(SelecaoSituacoes::alternar('em_atraso,pendente', 'em_atraso', VALIDAS_TESTE))->toBe('pendente')
        ->and(SelecaoSituacoes::alternar('pendente', 'pendente', VALIDAS_TESTE))->toBe('')
        ->and(SelecaoSituacoes::alternar('pendente,lixo', 'xyz', VALIDAS_TESTE))->toBe('pendente');
});
