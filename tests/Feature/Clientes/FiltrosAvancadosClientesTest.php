<?php

use App\Livewire\Clientes;
use App\Models\Empresa;
use App\Models\User;
use Livewire\Livewire;

/*
| Filtros avançados e ordenação na tela de Clientes (02/12/2026).
| ALFA (101, variável, Ana, 5 func., grupo Sol, CNPJ) · BETA (202, fixa, Bruno, 12 func., desde 10/2026)
| · GAMA (303, pró-labore, sem analista, sem nº de func., marcada para revisar) · DELTA (404, variável, 30 func., inativa).
*/

beforeEach(function () {
    $this->travelTo('2026-12-02 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMÉRCIO LTDA', 'grupo' => 'Grupo Sol',
        'qtd_funcionarios' => 5, 'analista_id' => $this->ana->id, 'documento' => '11222333000181']);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA', 'qtd_funcionarios' => 12,
        'tipo_folha' => 'fixa', 'analista_id' => $this->bruno->id, 'inicio_competencia' => '2026-10-01']);
    $this->gama = Empresa::factory()->create(['codigo' => '303', 'razao_social' => 'GAMA INDUSTRIA', 'tipo_folha' => 'prolabore',
        'revisar' => 'Conferir cadastro']);
    $this->delta = Empresa::factory()->create(['codigo' => '404', 'razao_social' => 'DELTA PARADA', 'qtd_funcionarios' => 30, 'ativo' => false]);
});

function telaClientes(User $u, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($u)->test(Clientes::class);
}

/** Nomes das empresas listadas, na ordem da tela. */
function clientesListados($tela): array
{
    return $tela->viewData('lista')->pluck('razao_social')->all();
}

function condFiltro(string $c, string $o, array $v): array
{
    return ['c' => $c, 'o' => $o, 'v' => $v];
}

it('texto: igual sem diferença de maiúsculas e acentos; em e exceto com lista (vazios entram no exceto)', function () {
    expect(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('razao_social', 'igual', ['  alfa comercio ltda '])]])))
        ->toBe(['ALFA COMÉRCIO LTDA']);
    expect(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('codigo', 'em', ['101, 303'])]])))
        ->toBe(['ALFA COMÉRCIO LTDA', 'GAMA INDUSTRIA']);
    expect(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('codigo', 'exceto', ['101; 202'])]])))
        ->toBe(['GAMA INDUSTRIA']);
    expect(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('grupo', 'exceto', ['GRUPO SOL'])]])))
        ->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA']);
});

it('número: igual, exceto (vazio entra), entre com os dois lados e com um lado aberto, em', function () {
    $nomes = fn (array $c, array $extra = []) => clientesListados(telaClientes($this->gerente, ['f' => [$c]] + $extra));

    expect($nomes(condFiltro('funcionarios', 'igual', ['12'])))->toBe(['BETA SERVICOS LTDA'])
        ->and($nomes(condFiltro('funcionarios', 'exceto', ['5'])))->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA'])
        ->and($nomes(condFiltro('funcionarios', 'entre', ['5', '12'])))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA'])
        ->and($nomes(condFiltro('funcionarios', 'entre', ['10', ''])))->toBe(['BETA SERVICOS LTDA'])
        ->and($nomes(condFiltro('funcionarios', 'entre', ['', '6'])))->toBe(['ALFA COMÉRCIO LTDA'])
        ->and($nomes(condFiltro('funcionarios', 'entre', ['12', '5'])))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA'])
        ->and($nomes(condFiltro('funcionarios', 'em', ['5; 30']), ['situacao' => 'todas']))->toBe(['ALFA COMÉRCIO LTDA', 'DELTA PARADA']);
});

it('lista fechada: igual, em, exceto e a opção "sem analista"', function () {
    $nomes = fn (array $c) => clientesListados(telaClientes($this->gerente, ['f' => [$c]]));

    expect($nomes(condFiltro('tipo_folha', 'igual', ['fixa'])))->toBe(['BETA SERVICOS LTDA'])
        ->and($nomes(condFiltro('tipo_folha', 'em', ['fixa', 'prolabore'])))->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA'])
        ->and($nomes(condFiltro('tipo_folha', 'exceto', ['variavel'])))->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA'])
        ->and($nomes(condFiltro('analista', 'igual', ['_vazio'])))->toBe(['GAMA INDUSTRIA'])
        ->and($nomes(condFiltro('analista', 'exceto', [(string) $this->ana->id])))->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA'])
        ->and($nomes(condFiltro('analista', 'exceto', ['_vazio'])))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA'])
        ->and($nomes(condFiltro('analista', 'em', [(string) $this->bruno->id, '_vazio'])))->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA']);
});

it('sim/não e mês (competência de início)', function () {
    expect(clientesListados(telaClientes($this->gerente, ['situacao' => 'todas', 'f' => [condFiltro('ativo', 'igual', ['nao'])]])))->toBe(['DELTA PARADA'])
        ->and(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('revisar', 'igual', ['sim'])]])))->toBe(['GAMA INDUSTRIA'])
        ->and(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('inicio', 'entre', ['', '2026-10'])]])))->toBe(['BETA SERVICOS LTDA'])
        ->and(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('inicio', 'em', ['11/2026'])]])))->toBe(['ALFA COMÉRCIO LTDA', 'GAMA INDUSTRIA']);
});

it('condições combinadas com E, e com os filtros rápidos', function () {
    expect(clientesListados(telaClientes($this->gerente, ['f' => [
        condFiltro('tipo_folha', 'em', ['variavel', 'fixa']),
        condFiltro('funcionarios', 'entre', ['10', '']),
    ]])))->toBe(['BETA SERVICOS LTDA']);
    // Filtro rápido "todas" + condição: soma com E.
    expect(clientesListados(telaClientes($this->gerente, ['situacao' => 'todas', 'busca' => 'a', 'f' => [condFiltro('funcionarios', 'entre', ['10', ''])]])))
        ->toBe(['BETA SERVICOS LTDA', 'DELTA PARADA']);
});

it('URL de ida e volta: o formulário mostra o que veio no link e aplicar grava a forma normalizada', function () {
    $t = telaClientes($this->gerente, ['f' => [condFiltro('funcionarios', 'em', ['5', '12']), condFiltro('inicio', 'igual', ['2026-11'])]])
        ->assertSet('f', [condFiltro('funcionarios', 'em', ['5', '12']), condFiltro('inicio', 'igual', ['2026-11-01'])])
        ->assertSee('Funcionários em 5, 12')
        ->assertSee('1ª competência atendida = 11/2026');
    expect($t->get('condicoes'))->toHaveCount(2)
        ->and($t->get('condicoes')[0]['v'])->toBe(['5; 12'])
        ->and($t->get('condicoes')[1]['v'])->toBe(['2026-11']);
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA']);

    // Pelo formulário: adicionar, escolher campo/operador/valores e aplicar.
    $t = telaClientes($this->gerente)
        ->call('adicionarCondicao')
        ->set('condicoes.0.c', 'tipo_folha')
        ->assertSet('condicoes.0.o', 'igual')
        ->set('condicoes.0.o', 'em')
        ->set('condicoes.0.v', ['prolabore', 'fixa', 'invalido'])
        ->call('aplicarFiltros')
        ->assertSet('f', [condFiltro('tipo_folha', 'em', ['prolabore', 'fixa'])]);
    expect(clientesListados($t))->toBe(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA']);

    $t->call('removerCondicao', $t->get('condicoes')[0]['k'])->assertSet('f', [])->assertSet('condicoes', []);
    expect(clientesListados($t))->toHaveCount(3);
});

it('campo, operador ou valor forjado é descartado sem erro', function () {
    $t = telaClientes($this->gerente, ['f' => [
        condFiltro('e.codigo) OR 1=1 --', 'igual', ['x']),
        condFiltro('codigo', 'like', ['%']),
        condFiltro('funcionarios', 'igual', ['5; DROP TABLE empresas']),
        condFiltro('inicio', 'entre', ['31/02/2026', '']),
        condFiltro('tipo_folha', 'em', ["fixa' OR '1'='1"]),
        ['c' => ['x'], 'o' => 'igual', 'v' => [['y']]],
        'lixo',
    ], 'ordem' => 'razao_social; drop'])->assertOk()->assertSet('f', [])->assertSet('ordem', '');
    expect(clientesListados($t))->toHaveCount(3);

    telaClientes($this->gerente, ['f' => 'texto'])->assertOk()->assertSet('f', []);
});

it('limite de condições e de itens na lista', function () {
    $muitas = array_fill(0, 15, condFiltro('codigo', 'exceto', ['999']));
    telaClientes($this->gerente, ['f' => $muitas])->assertCount('f', 10);

    $itens = implode(',', range(1, 500));
    $t = telaClientes($this->gerente, ['f' => [condFiltro('codigo', 'em', [$itens])]]);
    expect($t->get('f')[0]['v'])->toHaveCount(200);
});

it('CNPJ/CPF: quem vê o documento filtra (sem ir para a URL) e ordena; o visualizador não tem o campo', function () {
    // Pelo formulário: o filtro vale, mas a condição fica fora da URL ($f) — LGPD.
    $t = telaClientes($this->gerente)
        ->set('condicoes', [
            ['k' => 1, 'c' => 'documento', 'o' => 'igual', 'v' => ['11.222.333/0001-81']],
            ['k' => 2, 'c' => 'ativo', 'o' => 'igual', 'v' => ['sim']],
        ])->call('aplicarFiltros')
        ->assertSet('f', [condFiltro('ativo', 'igual', ['sim'])])
        ->assertSet('fPrivado', [condFiltro('documento', 'igual', ['11222333000181'])])
        ->assertSee('CNPJ/CPF = 11222333000181')
        ->assertSeeHtml('<option value="documento">CNPJ/CPF</option>');
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA'])
        ->and(json_encode($t->get('f')))->not->toContain('11222333000181');
    // Continua valendo nas próximas interações; remover a linha tira o filtro.
    $t->call('ordenarPor', 'documento')->assertSet('ordem', '-documento');
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA']);
    $t->call('removerCondicao', 1)->assertSet('fPrivado', [])->assertSet('f', [condFiltro('ativo', 'igual', ['sim'])]);
    expect(clientesListados($t))->toHaveCount(3);

    // Na URL, a condição do documento é descartada, inclusive para a gerência; a ordem pode ficar.
    $f = ['f' => [condFiltro('documento', 'igual', ['11.222.333/0001-81'])], 'ordem' => '-documento'];
    $t = telaClientes($this->gerente, $f)->assertSet('f', [])->assertSet('fPrivado', [])->assertSet('ordem', '-documento');
    // Só a ALFA tem documento: ela primeiro; vazios por último (desempate pelo id, no mesmo sentido).
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA', 'GAMA INDUSTRIA', 'BETA SERVICOS LTDA']);

    $vis = User::factory()->visualizador()->create();
    $t = telaClientes($vis, $f)->assertOk()->assertSet('f', [])->assertSet('ordem', '')
        ->assertDontSeeHtml('<option value="documento">')
        ->assertDontSeeHtml('ordenarPor(\'documento\')');
    expect(clientesListados($t))->toHaveCount(3);
    // Nem pelo formulário.
    $t->set('condicoes', [['k' => 1, 'c' => 'documento', 'o' => 'igual', 'v' => ['11222333000181']]])->call('aplicarFiltros')
        ->assertSet('f', [])->assertSet('fPrivado', []);
    $t->call('ordenarPor', 'documento')->assertSet('ordem', '');
});

it('remover uma condição tira só ela; o rascunho das outras linhas não é aplicado', function () {
    $t = telaClientes($this->gerente, ['f' => [condFiltro('tipo_folha', 'em', ['variavel', 'fixa']), condFiltro('funcionarios', 'entre', ['1', ''])]]);
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA']);
    $linhas = $t->get('condicoes');
    // Mexe na 2ª linha sem aplicar e remove a 1ª.
    $t->set('condicoes.1.v', ['100', ''])->call('removerCondicao', $linhas[0]['k'])
        ->assertSet('f', [condFiltro('funcionarios', 'entre', ['1', ''])])
        ->assertSet('condicoes.0.v', ['100', '']);
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA']);
    // Linha nova, nunca aplicada: remover não mexe no que está aplicado.
    $t->call('adicionarCondicao');
    $nova = collect($t->get('condicoes'))->last()['k'];
    $t->call('removerCondicao', $nova)->assertSet('f', [condFiltro('funcionarios', 'entre', ['1', ''])]);
});

it('voltar/avançar do navegador (filtro ou ordem mudando pela URL) volta à página 1', function () {
    Empresa::factory()->count(55)->create();
    telaClientes($this->gerente)->call('irParaPagina', 2)
        ->set('ordem', '-codigo')->assertSet('pagina', 1)
        ->call('irParaPagina', 2)
        ->set('f', [condFiltro('ativo', 'igual', ['sim'])])->assertSet('pagina', 1);
});

it('texto: espaços repetidos no meio também não fazem diferença', function () {
    Empresa::query()->whereKey($this->beta->id)->update(['razao_social' => 'BETA   SERVICOS  LTDA']);
    expect(clientesListados(telaClientes($this->gerente, ['f' => [condFiltro('razao_social', 'igual', ['beta servicos ltda'])]])))
        ->toBe(['BETA   SERVICOS  LTDA']);
});

it('ordenação: maior→menor, menor→maior e volta à padrão; vazios por último; aria-sort', function () {
    $t = telaClientes($this->gerente)->assertSet('ordem', '')
        ->call('ordenarPor', 'funcionarios')->assertSet('ordem', '-funcionarios')
        ->assertSeeHtml('aria-sort="descending"')->assertSee('▼');
    expect(clientesListados($t))->toBe(['BETA SERVICOS LTDA', 'ALFA COMÉRCIO LTDA', 'GAMA INDUSTRIA']);

    $t->call('ordenarPor', 'funcionarios')->assertSet('ordem', 'funcionarios')->assertSeeHtml('aria-sort="ascending"');
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA', 'GAMA INDUSTRIA']);

    $t->call('ordenarPor', 'funcionarios')->assertSet('ordem', '')->assertDontSeeHtml('aria-sort="ascending"');
    expect(clientesListados($t))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA', 'GAMA INDUSTRIA']);

    // Analista (nome) e tipo de folha pelo rótulo; link com a ordem na URL.
    expect(clientesListados(telaClientes($this->gerente, ['ordem' => '-analista'])))->toBe(['BETA SERVICOS LTDA', 'ALFA COMÉRCIO LTDA', 'GAMA INDUSTRIA'])
        ->and(clientesListados(telaClientes($this->gerente, ['ordem' => 'tipo_folha'])))->toBe(['ALFA COMÉRCIO LTDA', 'BETA SERVICOS LTDA', 'GAMA INDUSTRIA'])
        ->and(clientesListados(telaClientes($this->gerente, ['ordem' => '-codigo'])))->toBe(['GAMA INDUSTRIA', 'BETA SERVICOS LTDA', 'ALFA COMÉRCIO LTDA']);
});

it('mudar filtro avançado ou ordem volta à página 1', function () {
    Empresa::factory()->count(55)->create();
    $t = telaClientes($this->gerente)->call('irParaPagina', 2)->assertSet('pagina', 2)
        ->call('ordenarPor', 'codigo')->assertSet('pagina', 1)
        ->call('irParaPagina', 2)->assertSet('pagina', 2)
        ->call('adicionarCondicao')->set('condicoes.0.c', 'ativo')->set('condicoes.0.v', ['sim'])
        ->call('aplicarFiltros')->assertSet('pagina', 1)
        ->call('irParaPagina', 2)
        ->call('limparFiltros')->assertSet('pagina', 1)->assertSet('f', []);
});

it('o painel desenha todas as combinações de campo e operador, e troca de campo limpa o operador e os valores', function () {
    $t = telaClientes($this->gerente);
    $linhas = [];
    $k = 0;
    $catalogo = $t->viewData('catalogo');
    foreach ($catalogo->campos() as $campo) {
        foreach ($campo->operadores() as $o) {
            $linhas[] = ['k' => ++$k, 'c' => $campo->chave, 'o' => $o, 'v' => []];
        }
    }
    foreach (array_chunk($linhas, 10) as $lote) {
        $t->set('condicoes', $lote)->assertOk()->assertSee('incompleta — não aplicada');
    }

    $t->set('condicoes', [['k' => 1, 'c' => 'funcionarios', 'o' => 'entre', 'v' => ['1', '2']]])
        ->set('condicoes.0.c', 'tipo_folha')
        ->assertSet('condicoes.0.o', 'igual')->assertSet('condicoes.0.v', [])
        ->set('condicoes.0.v', ['fixa'])
        ->set('condicoes.0.o', 'em')->assertSet('condicoes.0.v', []);
});
