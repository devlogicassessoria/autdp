<?php

use App\Services\Acessorias\MapaObrigacoes;
use Tests\TestCaseSemBanco;

pest()->extend(TestCaseSemBanco::class);

it('mapeia a obrigação do Acessórias para os serviços (config dp.acessorias.mapa)', function (string $nome, array $servicos) {
    expect((new MapaObrigacoes)->servicosDe($nome))->toBe($servicos);
})->with([
    'DAE de doméstica conta para fgts e inss' => ['GUIA DAE', ['fgts', 'inss']],
    'recibo de pagamento' => ['RecibodePagamento', ['folha']],
    'recibo de doméstica' => ['Recibo de Pagamento - Doméstica', ['folha']],
    'guia FGTS' => ['GUIA FGTS', ['fgts']],
    'DARF INSS-IRRF' => ['GUIA DARF INSS-IRRF', ['inss']],
    'extrato mensal é complementar' => ['ExtratoMensal', []],
    'comparação exata (com espaços)' => ['Recibo de Pagamento', []],
    'comparação exata (caixa)' => ['guia dae', []],
    'DAE de 13º fora do escopo' => ['DAE - Doméstico 13º', []],
]);

it('aceita um mapa explícito', function () {
    expect((new MapaObrigacoes(['folha' => ['X']]))->servicosDe('X'))->toBe(['folha'])
        ->and((new MapaObrigacoes([]))->servicosDe('X'))->toBe([]);
});
