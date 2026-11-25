<?php

use App\Services\Acessorias\AcessoriasException;
use App\Services\Acessorias\ClienteAcessorias;
use App\Services\Acessorias\EntregaAcessorias;
use App\Services\Acessorias\ResultadoConsulta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCaseSemBanco;

pest()->extend(TestCaseSemBanco::class);

const TOKEN_TESTE = 'token-de-teste-123';
const URL_ACS = 'https://api.acessorias.com/deliveries/*';
/** CNPJ fictício (nunca usar documento real de cliente em teste). */
const DOC_TESTE = '11111111000111';
const DOC_TESTE_MASCARA = '11.111.111/0001-11';

beforeEach(function () {
    config()->set('dp.acessorias.base_url', 'https://api.acessorias.com');
    config()->set('dp.acessorias.token', TOKEN_TESTE);
    config()->set('dp.acessorias.pausa_ms', 600);
    config()->set('dp.acessorias.tentativas', 6);
    Http::preventStrayRequests();
    Sleep::fake();
});

/** Entrega no formato da API (todos os campos são strings). */
function entregaAcs(array $campos = []): array
{
    return $campos + [
        'Nome' => 'GUIA FGTS',
        'EntCompetencia' => '2026-10-01',
        'EntDtPrazo' => '2026-11-19',
        'EntDtAtraso' => '2026-11-24',
        'EntDtEntrega' => '2026-11-10',
        'EntDtFinalizacao' => '2026-11-10 14:32:00',
        'EntGuiaLida' => '',
        'Status' => 'Ent. antecipada',
        'EntLastDH' => '2026-11-10 14:32:00',
        'EntMulta' => '',
    ];
}

function respostaAcs(array $entregas): array
{
    return ['ID' => '1', 'Identificador' => DOC_TESTE_MASCARA, 'Razao' => 'EMPRESA FICTICIA DE TESTE LTDA', 'Fantasia' => 'FICTICIA', 'Entregas' => $entregas];
}

/** Garante a trava: tudo o que foi enviado é GET. */
function assertSoGet(): void
{
    $metodos = collect(Http::recorded())->map(fn (array $par) => $par[0]->method())->unique()->values()->all();
    expect($metodos)->toBe(['GET']);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET');
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
}

it('consulta só com GET, Bearer, Accept JSON e a janela da competência', function (string $competencia, string $inicio, string $fim) {
    Http::fake([URL_ACS => Http::response(respostaAcs([]), 200)]);

    (new ClienteAcessorias)->entregas(DOC_TESTE_MASCARA, $competencia);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $r) use ($inicio, $fim) {
        parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);

        return $r->method() === 'GET'
            && str_starts_with($r->url(), 'https://api.acessorias.com/deliveries/'.DOC_TESTE.'/?')
            && $r->hasHeader('Authorization', 'Bearer '.TOKEN_TESTE)
            && $r->hasHeader('Accept', 'application/json')
            && $q === ['DtInitial' => $inicio, 'DtFinal' => $fim, 'department_id' => '3', 'Pagina' => '1', 'comments' => '', 'config' => '']
            // comments e config vão SEM valor (contrato da API)
            && str_ends_with($r->url(), '&Pagina=1&comments&config');
    });
    assertSoGet();
})->with([
    'outubro → novembro' => ['2026-10', '2026-11-01', '2026-11-30'],
    'dezembro → janeiro do ano seguinte' => ['2026-12', '2027-01-01', '2027-01-31'],
    'janeiro → fevereiro (28 dias)' => ['2027-01-01', '2027-02-01', '2027-02-28'],
    'janeiro → fevereiro bissexto' => ['2028-01', '2028-02-01', '2028-02-29'],
]);

it('aceita a competência como data', function () {
    expect(ClienteAcessorias::janela(new DateTimeImmutable('2026-10-31')))->toBe(['2026-11-01', '2026-11-30'])
        ->and(ClienteAcessorias::janela('2026-12-15'))->toBe(['2027-01-01', '2027-01-31']);
});

it('documento fora do padrão do banco é recusado sem chamar a API', function (string $documento) {
    expect(ClienteAcessorias::normalizarDocumento($documento))->toBeNull();

    Http::fake();
    $r = (new ClienteAcessorias)->entregas($documento, '2026-10');
    expect($r->resultado)->toBe(ResultadoConsulta::ERRO)
        ->and($r->mensagemErro)->not->toContain(strtoupper($documento));
    Http::assertNothingSent();
})->with([
    'CPF com letra' => ['1234567890A'],
    'CNPJ com letra no dígito verificador' => ['12.abc.345/0001-x9'],
    'CNPJ com letra no último dígito' => ['1234567800011X'],
    '13 caracteres' => ['1234567890123'],
    'CPF com letra minúscula' => ['123.456.789-0a'],
]);

it('competência inválida é recusada sem chamar a API', function () {
    Http::fake();
    expect(fn () => (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-13'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('normaliza o documento e recusa tamanhos inválidos sem chamar a API', function () {
    expect(ClienteAcessorias::normalizarDocumento('123.456.789-01'))->toBe('12345678901')
        ->and(ClienteAcessorias::normalizarDocumento(DOC_TESTE_MASCARA))->toBe(DOC_TESTE)
        ->and(ClienteAcessorias::normalizarDocumento('12.abc.345/0001-x'))->toBeNull()
        ->and(ClienteAcessorias::normalizarDocumento('12.ABC.345/01DE-35'))->toBe('12ABC34501DE35')
        ->and(ClienteAcessorias::normalizarDocumento('1234'))->toBeNull();

    Http::fake();
    $r = (new ClienteAcessorias)->entregas('1234', '2026-10');
    expect($r->resultado)->toBe(ResultadoConsulta::ERRO)
        ->and($r->mensagemErro)->not->toContain('1234');
    Http::assertNothingSent();
});

it('204 → sem_dados', function () {
    Http::fake([URL_ACS => Http::response(null, 204)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->resultado)->toBe(ResultadoConsulta::SEM_DADOS)->and($r->entregas)->toBe([]);
    Http::assertSentCount(1);
    assertSoGet();
});

it('percorre as páginas até o 204', function () {
    Http::fake([URL_ACS => Http::sequence()
        ->push(respostaAcs(array_fill(0, 50, entregaAcs())), 200)
        ->push(null, 204)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->resultado)->toBe(ResultadoConsulta::OK)->and($r->entregas)->toHaveCount(50);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'Pagina=2'));
    assertSoGet();
});

it('página com menos de 50 itens não chama a próxima', function () {
    Http::fake([URL_ACS => Http::sequence()
        ->push(respostaAcs(array_fill(0, 50, entregaAcs())), 200)
        ->push(respostaAcs(array_fill(0, 3, entregaAcs())), 200)
        ->push(null, 204)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->entregas)->toHaveCount(53);
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'Pagina=3'));
});

it('pausa entre chamadas sequenciais', function () {
    Http::fake([URL_ACS => Http::response(null, 204)]);
    $cliente = new ClienteAcessorias;

    $cliente->entregas(DOC_TESTE, '2026-10');
    Sleep::assertNeverSlept();

    $cliente->entregas('12345678901', '2026-10');
    Sleep::assertSleptTimes(1);
    Sleep::assertSequence([Sleep::for(600)->milliseconds()]);
});

it('429 seguido de 200 → ok (espera Retry-After quando vem)', function () {
    Http::fake([URL_ACS => Http::sequence()
        ->push('', 429, ['Retry-After' => '3'])
        ->push(respostaAcs([entregaAcs()]), 200)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->resultado)->toBe(ResultadoConsulta::OK)->and($r->entregas)->toHaveCount(1);
    Http::assertSentCount(2);
    Sleep::assertSequence([Sleep::for(3000)->milliseconds(), Sleep::for(600)->milliseconds()]);
    assertSoGet();
});

it('429 sem Retry-After usa espera crescente', function () {
    Http::fake([URL_ACS => Http::sequence()
        ->push('', 429)->push('', 429)
        ->push(respostaAcs([entregaAcs()]), 200)]);

    (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    Sleep::assertSequence([
        Sleep::for(600)->milliseconds(),
        Sleep::for(600)->milliseconds(),
        Sleep::for(1200)->milliseconds(),
        Sleep::for(600)->milliseconds(),
    ]);
});

it('429 em todas as tentativas → erro sem token nem documento na mensagem', function () {
    Http::fake([URL_ACS => Http::response('', 429)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->resultado)->toBe(ResultadoConsulta::ERRO)
        ->and($r->mensagemErro)->toContain('429')
        ->and($r->mensagemErro)->not->toContain(TOKEN_TESTE)
        ->and($r->mensagemErro)->not->toContain(DOC_TESTE);
    Http::assertSentCount(6);
    assertSoGet();
});

it('erro de conexão é repetido e depois vira erro sem a URL', function () {
    Http::fake([URL_ACS => fn () => throw new ConnectionException('cURL error 28 em https://api.acessorias.com/deliveries/'.DOC_TESTE.'/')]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->resultado)->toBe(ResultadoConsulta::ERRO)
        ->and($r->mensagemErro)->toContain('conexão')
        ->and($r->mensagemErro)->not->toContain(DOC_TESTE);
});

it('outro status HTTP → erro sem repetir', function () {
    Http::fake([URL_ACS => Http::response('', 404)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->resultado)->toBe(ResultadoConsulta::ERRO)->and($r->mensagemErro)->toContain('404');
    Http::assertSentCount(1);
});

it('401 → AcessoriasException clara, sem o token', function () {
    Http::fake([URL_ACS => Http::response('', 401)]);

    expect(fn () => (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10'))
        ->toThrow(function (AcessoriasException $e) {
            expect($e->getMessage())->toContain('token')->not->toContain(TOKEN_TESTE);
        });
    Http::assertSentCount(1);
    assertSoGet();
});

it('token vazio → AcessoriasException sem chamar a API', function (?string $token) {
    config()->set('dp.acessorias.token', $token);
    Http::fake();

    expect(fn () => (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10'))
        ->toThrow(AcessoriasException::class, 'ACESSORIAS_TOKEN');
    Http::assertNothingSent();
})->with(['nulo' => [null], 'vazio' => [''], 'só espaços' => ['  ']]);

it('converte a entrega: datas, não enviado, guia lida e status', function () {
    Http::fake([URL_ACS => Http::response(respostaAcs([
        entregaAcs(['Nome' => 'RecibodePagamento', 'EntDtPrazo' => '2026-11-25', 'EntDtAtraso' => '2026-11-25', 'EntDtEntrega' => '0000-00-00', 'EntDtFinalizacao' => '', 'Status' => 'Pendente']),
        entregaAcs(['EntGuiaLida' => 'Guia já acessada/lida', 'EntDtFinalizacao' => '2026-10-02 00:00:00']),
    ]), 200)]);

    [$pendente, $enviada] = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10')->entregas;

    expect($pendente)->toBeInstanceOf(EntregaAcessorias::class)
        ->and($pendente->obrigacao)->toBe('RecibodePagamento')
        ->and($pendente->competencia->format('Y-m-d'))->toBe('2026-10-01')
        ->and($pendente->prazoTecnico->format('Y-m-d'))->toBe('2026-11-25')
        ->and($pendente->enviadoEm)->toBeNull()
        ->and($pendente->finalizadoEm)->toBeNull()
        ->and($pendente->guiaLida)->toBeFalse()
        ->and($pendente->statusAcs)->toBe('Pendente');

    expect($enviada->enviadoEm->format('Y-m-d'))->toBe('2026-11-10')
        ->and($enviada->atrasoAPartir->format('Y-m-d'))->toBe('2026-11-24')
        ->and($enviada->finalizadoEm->format('Y-m-d H:i:s'))->toBe('2026-10-02 00:00:00')
        ->and($enviada->finalizadoEm->getTimezone()->getName())->toBe('America/Sao_Paulo')
        ->and($enviada->guiaLida)->toBeTrue();
});

it('datas inválidas viram null', function (mixed $valor) {
    expect(EntregaAcessorias::data($valor))->toBeNull()
        ->and(EntregaAcessorias::dataHora($valor))->toBeNull();
})->with(['zeros' => ['0000-00-00'], 'zeros com hora' => ['0000-00-00 00:00:00'], 'vazio' => [''], 'nulo' => [null], 'lixo' => ['abc'], '30 de fevereiro' => ['2026-02-30'], 'array' => [[]]]);

it('filtra pela competência e descarta as outras', function () {
    Http::fake([URL_ACS => Http::response(respostaAcs([
        entregaAcs(['EntCompetencia' => '2026-10-01']),
        entregaAcs(['EntCompetencia' => '2026-09-01']),
        entregaAcs(['EntCompetencia' => '2026-11-01']),
        entregaAcs(['EntCompetencia' => '']),
    ]), 200)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');

    expect($r->entregas)->toHaveCount(1)
        ->and($r->entregas[0]->competencia->format('Y-m'))->toBe('2026-10');
});

it('só entregas de outras competências → sem_dados', function () {
    Http::fake([URL_ACS => Http::response(respostaAcs([entregaAcs(['EntCompetencia' => '2026-09-01'])]), 200)]);

    expect((new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10')->resultado)->toBe(ResultadoConsulta::SEM_DADOS);
});

it('pede comments e config, guarda só o histórico interpretado e descarta o texto cru (LGPD)', function () {
    $texto = 'Mudou o Status: de Pendente para Ent. antecipada. Anexo: Arquivo Ficticio (15).pdf (IP: 203.0.113.9) (e-Contínuo)'
        ."\n• 02/11/2026 14:40:57 Guia enviada (via agendamento) para CLIENTE FICTICIO."
        ."\n• Guia enviada para CLIENTE FICTICIO (E-mail: cliente@exemplo.invalid / WhatsApp: 62 98888-7777)"
        ."\n• 12/11/2026 10:44:23 CLIENTE FICTICIO acessou o arquivo (via link do e-mail) através do IP: 203.0.113.9 - e-mail: cliente@exemplo.invalid."
        ."\n• Atestado do funcionário X";
    Http::fake([URL_ACS => Http::response(respostaAcs([
        entregaAcs([
            'RespEntrega' => 'ANALISTA FICTICIA',
            'Config' => ['EntID' => '987654', 'RespEntrega' => 'ANALISTA FICTICIA', 'RespPrazo' => 'OUTRA ANALISTA', 'RespEntregaEmail' => 'analista@exemplo.invalid'],
            'Comentarios' => [['Nome' => 'CLIENTE FICTICIO', 'Email' => 'cliente@exemplo.invalid', 'Data' => '2026-11-10 14:32:00', 'Texto' => $texto]],
        ]),
    ]), 200)]);

    $r = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10');
    $e = $r->entregas[0];

    expect(array_keys(get_object_vars($e)))->toBe([
        'obrigacao', 'competencia', 'statusAcs', 'prazoTecnico', 'atrasoAPartir', 'enviadoEm', 'finalizadoEm', 'guiaLida',
        'entId', 'responsavelEntrega', 'historico',
    ])
        ->and($e->entId)->toBe(987654)
        ->and($e->responsavelEntrega)->toBe('ANALISTA FICTICIA')
        ->and(array_map(fn ($ev) => $ev->tipo, $e->eventos()))->toBe(['envio', 'status', 'envio', 'outro', 'visualizacao'])
        ->and($e->historico->visualizacoes)->toBe(1)
        ->and($e->historico->primeiraVisualizacaoEm->format('Y-m-d H:i:s'))->toBe('2026-11-12 10:44:23')
        ->and($e->historico->enviadaEm->format('Y-m-d H:i:s'))->toBe('2026-11-10 14:32:00')
        ->and($e->historico->canalEnvio)->toBe('email_whatsapp');

    $saida = serialize($r);
    foreach (['@', 'CLIENTE FICTICIO', 'exemplo', '98888', '203.0.113', 'Arquivo Ficticio', '.pdf', 'Atestado', 'OUTRA ANALISTA', 'EMPRESA FICTICIA'] as $proibido) {
        expect($saida)->not->toContain($proibido);
    }
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '&comments&config'));
    assertSoGet();
});

it('sem Config: EntID e responsável vêm da raiz ou ficam nulos; e-mail no lugar do nome é descartado', function (array $campos, ?int $id, ?string $resp) {
    Http::fake([URL_ACS => Http::response(respostaAcs([entregaAcs($campos)]), 200)]);

    $e = (new ClienteAcessorias)->entregas(DOC_TESTE, '2026-10')->entregas[0];

    expect($e->entId)->toBe($id)->and($e->responsavelEntrega)->toBe($resp)->and($e->eventos())->toBe([]);
})->with([
    'nada' => [[], null, null],
    'raiz' => [['EntID' => '12', 'RespEntrega' => '  ANALISTA   X '], 12, 'ANALISTA X'],
    'Config como lista' => [['Config' => [['EntID' => 34]]], 34, null],
    'id inválido' => [['Config' => ['EntID' => 'abc']], null, null],
    'id zero' => [['Config' => ['EntID' => '0']], null, null],
    'e-mail no responsável' => [['RespEntrega' => 'a@b.c'], null, null],
]);

it('nunca escreve: a classe só expõe métodos de leitura e não chama verbos de escrita', function () {
    $publicos = collect((new ReflectionClass(ClienteAcessorias::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn (ReflectionMethod $m) => $m->getName())->sort()->values()->all();

    expect($publicos)->toBe(['__construct', 'entregas', 'janela', 'normalizarDocumento']);

    $codigo = file_get_contents((new ReflectionClass(ClienteAcessorias::class))->getFileName());
    expect($codigo)->not->toMatch('/->\s*(post|put|patch|delete|send)\s*\(/i')
        ->and(preg_match_all('/Http::/', $codigo))->toBe(1);
});
