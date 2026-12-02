<?php

use App\Support\CampoFiltro;
use App\Support\FiltrosAvancados;

function catalogoTeste(): FiltrosAvancados
{
    return new FiltrosAvancados([
        CampoFiltro::texto('nome', 'Nome', 'e.nome'),
        CampoFiltro::texto('doc', 'Documento', 'e.doc', apenasDigitos: true),
        CampoFiltro::numero('qtd', 'Quantidade', 'e.qtd'),
        CampoFiltro::data('prazo', 'Prazo', 'r.prazo'),
        CampoFiltro::mes('inicio', 'Início', 'e.inicio'),
        CampoFiltro::lista('tipo', 'Tipo', 'e.tipo', ['fixa' => 'Fixa', 'variavel' => 'Variáveis']),
        CampoFiltro::lista('analista', 'Analista', 'e.analista_id', [7 => 'Ana'], 'Sem analista'),
        CampoFiltro::lista('situacao', 'Situação', 'CASE WHEN r.prazo < ?::date THEN 1 END', ['1' => 'Atraso'], 'Sem', bindings: ['2026-12-02']),
        CampoFiltro::simNao('ativo', 'Ativo', 'e.ativo'),
        CampoFiltro::listaIds('resp', 'Responsável', 'r.responsavel_id', [7 => 'Ana', 'x' => 'inválido'], 'Sem responsável'),
    ]);
}

function condUnit(string $c, string $o, mixed $v): array
{
    return ['c' => $c, 'o' => $o, 'v' => $v];
}

it('operadores por tipo de campo', function () {
    $ops = fn (string $campo) => catalogoTeste()->campo($campo)->operadores();
    expect($ops('nome'))->toBe(['igual', 'exceto', 'em'])
        ->and($ops('tipo'))->toBe(['igual', 'exceto', 'em'])
        ->and($ops('qtd'))->toBe(['igual', 'exceto', 'entre', 'em'])
        ->and($ops('prazo'))->toBe(['igual', 'exceto', 'entre', 'em'])
        ->and($ops('ativo'))->toBe(['igual']);
});

it('lê e normaliza condições válidas', function (array $bruto, array $esperado) {
    expect(catalogoTeste()->ler([$bruto]))->toBe([$esperado]);
})->with([
    'texto igual apara e junta espaços' => [condUnit('nome', 'igual', ['  José   da Silva ']), condUnit('nome', 'igual', ['José da Silva'])],
    'texto em: vírgula e ;, repetidos (sem acento/maiúsculas) uma vez' => [condUnit('nome', 'em', ['Ana, ANA; ána ; Bia']), condUnit('nome', 'em', ['Ana', 'Bia'])],
    'documento só dígitos' => [condUnit('doc', 'igual', ['11.222.333/0001-81']), condUnit('doc', 'igual', ['11222333000181'])],
    'número com vírgula decimal' => [condUnit('qtd', 'igual', ['1.234,5']), condUnit('qtd', 'igual', ['1234.5'])],
    'número em lista com vírgula' => [condUnit('qtd', 'em', ['1, 2,3']), condUnit('qtd', 'em', ['1', '2', '3'])],
    'número em lista com ; (vírgula decimal)' => [condUnit('qtd', 'em', ['1; 2,5;3']), condUnit('qtd', 'em', ['1', '2.5', '3'])],
    'ids: só opções inteiras' => [condUnit('resp', 'em', ['7', 'x', '_vazio']), condUnit('resp', 'em', ['7', '_vazio'])],
    'data dd/mm/aaaa' => [condUnit('prazo', 'igual', ['05/12/2026']), condUnit('prazo', 'igual', ['2026-12-05'])],
    'entre com lado aberto' => [condUnit('prazo', 'entre', ['', '2026-12-31']), condUnit('prazo', 'entre', ['', '2026-12-31'])],
    'entre invertido é trocado' => [condUnit('qtd', 'entre', ['10', '2']), condUnit('qtd', 'entre', ['2', '10'])],
    'mês' => [condUnit('inicio', 'entre', ['2026-11', '12/2026']), condUnit('inicio', 'entre', ['2026-11-01', '2026-12-01'])],
    'lista: só opções válidas' => [condUnit('tipo', 'em', ['fixa', 'xyz', 'fixa']), condUnit('tipo', 'em', ['fixa'])],
    'lista: opção vazio' => [condUnit('analista', 'exceto', ['_vazio', '7']), condUnit('analista', 'exceto', ['_vazio', '7'])],
    'sim/não' => [condUnit('ativo', 'igual', ['nao']), condUnit('ativo', 'igual', ['nao'])],
    'valor único fora de lista' => [condUnit('nome', 'igual', 'Ana'), condUnit('nome', 'igual', ['Ana'])],
]);

it('descarta condições inválidas sem erro', function (mixed $bruto) {
    expect(catalogoTeste()->ler([$bruto]))->toBe([]);
})->with([
    'campo desconhecido' => [condUnit('e.nome; drop', 'igual', ['x'])],
    'operador desconhecido' => [condUnit('nome', 'like', ['%x%'])],
    'operador de outro tipo' => [condUnit('nome', 'entre', ['a', 'b'])],
    'sim/não com em' => [condUnit('ativo', 'em', ['sim'])],
    'sem valor' => [condUnit('nome', 'igual', ['  '])],
    'entre vazio' => [condUnit('qtd', 'entre', ['', ''])],
    'número inválido' => [condUnit('qtd', 'igual', ['1; DROP TABLE x'])],
    'data inválida' => [condUnit('prazo', 'igual', ['31/02/2026'])],
    'data num entre' => [condUnit('prazo', 'entre', ['2026-01-01', 'amanhã'])],
    'opção fora da lista' => [condUnit('tipo', 'igual', ["fixa' OR '1'='1"])],
    'valor grande demais' => [condUnit('nome', 'igual', [str_repeat('a', 201)])],
    'campo não texto' => [['c' => ['nome'], 'o' => 'igual', 'v' => ['x']]],
    'valor aninhado' => [condUnit('nome', 'igual', [['x']])],
    'escalar' => ['lixo'],
]);

it('limita condições e itens; entrada que não é lista vira vazio', function () {
    $f = catalogoTeste();
    expect($f->ler(array_fill(0, 30, condUnit('nome', 'igual', ['a']))))->toHaveCount(FiltrosAvancados::LIMITE_CONDICOES)
        ->and($f->ler([condUnit('qtd', 'em', [implode(',', range(1, 1000))])])[0]['v'])->toHaveCount(FiltrosAvancados::LIMITE_VALORES)
        ->and($f->ler('f=1'))->toBe([])
        ->and($f->ler(null))->toBe([]);
});

it('gera SQL parametrizado por operador', function (string $campo, string $op, array $valores, string $sql, array $bindings) {
    $f = catalogoTeste();
    expect($f->sql($f->campo($campo), $op, $valores))->toBe([$sql, $bindings]);
})->with([
    'número igual' => ['qtd', 'igual', ['5'], '((e.qtd) = ?::numeric)', ['5']],
    'número exceto (vazios entram)' => ['qtd', 'exceto', ['1', '2'], '((e.qtd) IS NULL OR (e.qtd) NOT IN (?::numeric, ?::numeric))', ['1', '2']],
    'data entre' => ['prazo', 'entre', ['2026-12-01', '2026-12-31'], '((r.prazo) >= ?::date AND (r.prazo) <= ?::date)', ['2026-12-01', '2026-12-31']],
    'data entre aberto em cima' => ['prazo', 'entre', ['2026-12-01', ''], '((r.prazo) >= ?::date)', ['2026-12-01']],
    'data entre aberto embaixo' => ['prazo', 'entre', ['', '2026-12-31'], '((r.prazo) <= ?::date)', ['2026-12-31']],
    'data em' => ['prazo', 'em', ['2026-12-01'], '((r.prazo) IN (?::date))', ['2026-12-01']],
    'lista em' => ['tipo', 'em', ['fixa', 'variavel'], '((e.tipo)::text IN (?, ?))', ['fixa', 'variavel']],
    'lista igual vazio' => ['analista', 'igual', ['_vazio'], '((e.analista_id) IS NULL)', []],
    'lista em com vazio' => ['analista', 'em', ['7', '_vazio'], '((e.analista_id)::text IN (?) OR (e.analista_id) IS NULL)', ['7']],
    'lista exceto' => ['analista', 'exceto', ['7'], '((e.analista_id) IS NULL OR NOT ((e.analista_id)::text IN (?)))', ['7']],
    'lista exceto vazio' => ['analista', 'exceto', ['_vazio', '7'], '((e.analista_id) IS NOT NULL AND NOT ((e.analista_id)::text IN (?)))', ['7']],
    'sim' => ['ativo', 'igual', ['sim'], '((e.ativo) IS TRUE)', []],
    'não' => ['ativo', 'igual', ['nao'], '((e.ativo) IS NOT TRUE)', []],
    'documento' => ['doc', 'em', ['1', '2'], "(coalesce((e.doc), '') IN (?, ?))", ['1', '2']],
    'ids em (coluna inteira, parâmetro inteiro)' => ['resp', 'em', ['7', '_vazio'], '((r.responsavel_id) IN (?::bigint) OR (r.responsavel_id) IS NULL)', [7]],
    'ids exceto' => ['resp', 'exceto', ['7'], '((r.responsavel_id) IS NULL OR NOT ((r.responsavel_id) IN (?::bigint)))', [7]],
]);

it('texto compara sem acento e maiúsculas', function () {
    $f = catalogoTeste();
    [$sql, $b] = $f->sql($f->campo('nome'), 'exceto', ['Ana', 'Bia']);
    expect($sql)->toStartWith("(lower(translate(regexp_replace(btrim(coalesce((e.nome), '')), '\\s+', ' ', 'g'), ")
        ->and($sql)->toContain(" NOT IN (lower(translate(regexp_replace(btrim(coalesce(?::text, '')), '\\s+', ' ', 'g'), ")
        ->and(substr_count($sql, '?'))->toBe(2)
        ->and($b)->toBe(['Ana', 'Bia']);
});

it('expressão com parâmetro repete o parâmetro a cada uso, na ordem do SQL', function () {
    $f = catalogoTeste();
    [$sql, $b] = $f->sql($f->campo('situacao'), 'exceto', ['_vazio', '1']);
    expect($sql)->toBe('((CASE WHEN r.prazo < ?::date THEN 1 END) IS NOT NULL AND NOT ((CASE WHEN r.prazo < ?::date THEN 1 END)::text IN (?)))')
        ->and($b)->toBe(['2026-12-02', '2026-12-02', '1']);
});

it('descreve a condição e devolve o formulário a partir da URL', function () {
    $f = catalogoTeste();
    expect($f->descrever(condUnit('prazo', 'entre', ['2026-12-01', ''])))->toBe('Prazo a partir de 01/12/2026')
        ->and($f->descrever(condUnit('analista', 'em', ['_vazio', '7'])))->toBe('Analista em Sem analista, Ana')
        ->and($f->descrever(condUnit('inicio', 'igual', ['2026-11-01'])))->toBe('Início = 11/2026');

    $k = 0;
    expect($f->paraFormulario([condUnit('prazo', 'em', ['2026-12-01', '2026-12-02']), condUnit('inicio', 'entre', ['2026-11-01', '']), condUnit('tipo', 'em', ['fixa'])], $k))
        ->toBe([
            ['k' => 1, 'c' => 'prazo', 'o' => 'em', 'v' => ['01/12/2026; 02/12/2026']],
            ['k' => 2, 'c' => 'inicio', 'o' => 'entre', 'v' => ['2026-11', '']],
            ['k' => 3, 'c' => 'tipo', 'o' => 'em', 'v' => ['fixa']],
        ]);
    // Número com decimal: o formulário mostra vírgula decimal separada por ";", e a releitura volta igual.
    $k = 0;
    $numeros = [condUnit('qtd', 'em', ['1.5', '2']), condUnit('qtd', 'exceto', ['3'])];
    $form = $f->paraFormulario($numeros, $k);
    expect($form[0]['v'])->toBe(['1,5; 2'])
        ->and($f->ler($form))->toBe($numeros);

    // Ida e volta: o formulário relido dá as mesmas condições.
    $k = 0;
    $cond = [condUnit('prazo', 'em', ['2026-12-01', '2026-12-02']), condUnit('inicio', 'entre', ['2026-11-01', '']), condUnit('nome', 'exceto', ['Ana', 'Bia'])];
    expect($f->ler($f->paraFormulario($cond, $k)))->toBe($cond);
});

it('saneia a forma do formulário vindo do navegador: chaves válidas e únicas', function () {
    $k = 5;
    expect(FiltrosAvancados::sanearFormulario([
        'x',
        ['c' => 1, 'o' => null, 'v' => 'a'],
        ['k' => 2, 'c' => 'nome', 'o' => 'igual', 'v' => [['x'], 'b']],
        ['k' => 2, 'c' => 'qtd', 'o' => 'igual', 'v' => ['1']],      // chave repetida: descartada
        ['k' => -3, 'c' => 'qtd', 'o' => 'igual', 'v' => ['2']],     // chave inválida: renumerada
        ['k' => '40', 'c' => 'qtd', 'o' => 'igual', 'v' => ['3']],   // texto com dígitos: aceito
    ], $k))->toBe([
        ['k' => 6, 'c' => '', 'o' => '', 'v' => []],
        ['k' => 2, 'c' => 'nome', 'o' => 'igual', 'v' => ['', 'b']],
        ['k' => 7, 'c' => 'qtd', 'o' => 'igual', 'v' => ['2']],
        ['k' => 40, 'c' => 'qtd', 'o' => 'igual', 'v' => ['3']],
    ]);
    expect($k)->toBe(40);   // a próxima chave nova não colide
});
