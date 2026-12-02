<?php

use App\Domain\Onvio\Avisos;
use App\Domain\Onvio\OnvioException;
use App\Livewire\PendenciasOnvio;
use App\Livewire\SinoOnvio;
use App\Livewire\Solicitacoes;
use App\Models\Empresa;
use App\Models\Solicitacao;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->acme = Empresa::factory()->create(['codigo' => '12', 'razao_social' => 'ACME ASSESSORIA EMPRESARIAL', 'analista_id' => $this->ana->id]);
    $this->rita = User::factory()->create(['nome' => 'Rita']);
    $this->sigma = Empresa::factory()->create(['codigo' => '888', 'razao_social' => 'SIGMA TELECOMUNICAÇÕES PE LTDA',
        'analista_id' => $this->rita->id]);
    foreach (['1086' => 'KAPPA ALFA COMERCIO', '1087' => 'KAPPA ALFA SERVICOS', '1088' => 'KAPPA ALFA INDUSTRIA'] as $cod => $nome) {
        Empresa::factory()->create(['codigo' => (string) $cod, 'razao_social' => $nome]);
    }
});

function fixtureOnvio(string $nome, array $troca = []): array
{
    return $troca + json_decode(file_get_contents(base_path("tests/Fixtures/onvio/{$nome}.json")), true);
}

function registrarOnvio(array $payload): string
{
    return DB::selectOne('SELECT registrar_evento_onvio(?::jsonb) AS r', [json_encode($payload)])->r;
}

function avisoOnvio(string $id): object
{
    return DB::table('onvio_solicitacoes')->where('onvio_id', $id)->first();
}

const FERIAS = '7B4B073A38514C699F4DFDC30D13848C';
const RESCISAO = 'F037F50A008B4060967573E67ED762BA';
const CADASTRO = '017923309ABD41CE8F2DC51EB5131614';

// ---------------------------------------------------------------- função do banco (contrato com o n8n)

it('nova solicitação: status, abertura e cliente casado pelo nome (sem LTDA)', function () {
    expect(registrarOnvio(fixtureOnvio('ferias-cadastrada')))->toBe('registrado');

    expect(avisoOnvio(FERIAS))
        ->status->toBe('Aguardando escritório')->ultimo_evento->toBe('cadastrada')
        ->cod_cliente->toBe('12')->cliente_ok->toBeTrue()->responsavel->toBe('Ana')->lida->toBeFalse();
    expect(avisoOnvio(FERIAS)->aberta_em)->not->toBeNull();
    expect(DB::table('onvio_eventos')->count())->toBe(1);
});

it('o mesmo e-mail não gera dois eventos (message_id), nem sem message_id', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    expect(registrarOnvio(fixtureOnvio('ferias-cadastrada')))->toBe('duplicado');

    $sem = fixtureOnvio('ferias-tramite', ['message_id' => '']);
    expect(registrarOnvio($sem))->toBe('registrado')->and(registrarOnvio($sem))->toBe('duplicado');
    expect(DB::table('onvio_eventos')->count())->toBe(2);
});

it('trâmite: "Nova movimentação", volta a não conferido e preserva a abertura', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    $aberta = avisoOnvio(FERIAS)->aberta_em;
    app(Avisos::class)->conferir(FERIAS, $this->ana);

    registrarOnvio(fixtureOnvio('ferias-tramite'));
    expect(avisoOnvio(FERIAS))->status->toBe('Nova movimentação')->lida->toBeFalse()->lida_por->toBeNull()->aberta_em->toBe($aberta);
});

it('evento antigo que chega atrasado não muda status nem conferência', function () {
    registrarOnvio(fixtureOnvio('ferias-tramite'));
    app(Avisos::class)->conferir(FERIAS, $this->ana);
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));   // mais antigo

    expect(avisoOnvio(FERIAS))->status->toBe('Nova movimentação')->lida->toBeTrue()->aberta_em->not->toBeNull();
});

it('rescisão: casa sem acento × com acento e o responsável é o analista da empresa', function () {
    registrarOnvio(fixtureOnvio('rescisao-concluida'));
    expect(avisoOnvio(RESCISAO))->cod_cliente->toBe('888')->cliente_ok->toBeTrue()->responsavel->toBe('Rita')->status->toBe('Concluída')
        ->aberta_em->toBeNull();
});

it('rescisão confirmada à mão: o responsável é o analista da empresa escolhida', function () {
    registrarOnvio(fixtureOnvio('rescisao-concluida', ['cliente_onvio' => 'KAPPA ALFA']));
    expect(avisoOnvio(RESCISAO))->cliente_ok->toBeFalse()->responsavel->toBeNull();

    app(Avisos::class)->confirmarCliente(RESCISAO, $this->sigma->id, $this->ana);

    expect(avisoOnvio(RESCISAO))->cod_cliente->toBe('888')->cliente_ok->toBeTrue()->responsavel->toBe('Rita');
});

it('cliente ambíguo fica a confirmar com os candidatos; confirmado, a função não sobrescreve', function () {
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));
    expect(avisoOnvio(CADASTRO))->cod_cliente->toBe('1086|1087|1088')->cliente_ok->toBeFalse()->responsavel->toBeNull();

    app(Avisos::class)->confirmarCliente(CADASTRO, $this->acme->id, $this->ana);
    registrarOnvio(fixtureOnvio('cadastro-ambiguo', ['message_id' => '<msg-9@exemplo.invalid>', 'recebido_em' => '2026-11-22T12:00:00Z']));

    expect(avisoOnvio(CADASTRO))->cod_cliente->toBe('12')->cliente_ok->toBeTrue()->responsavel->toBe('Ana');
    expect(DB::table('historico')->where(['entidade' => 'empresa', 'entidade_id' => $this->acme->id, 'acao' => 'vinculo_onvio'])->count())->toBe(1);
});

it('recusa aviso com ID, link ou data inválidos', function (array $troca) {
    expect(fn () => DB::transaction(fn () => registrarOnvio(fixtureOnvio('ferias-cadastrada', $troca))))->toThrow(QueryException::class);
    expect(DB::table('onvio_eventos')->count())->toBe(0);
})->with([
    'id' => [['onvio_id' => "1' OR 1=1"]],
    'link de fora' => [['link' => 'https://exemplo.invalid/service-requesting/x?id=1']],
    'data' => [['recebido_em' => 'ontem']],
]);

it('n8n_writer só executa a função: não lê nem grava tabelas', function () {
    if (! DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'n8n_writer'")) {
        $this->markTestSkipped('papel n8n_writer não existe neste banco');
    }
    try {
        DB::statement('SET ROLE n8n_writer');
        expect(registrarOnvio(fixtureOnvio('ferias-cadastrada')))->toBe('registrado');
        foreach (['SELECT * FROM empresas', 'SELECT * FROM onvio_solicitacoes', 'SELECT * FROM solicitacoes',
            'UPDATE onvio_solicitacoes SET lida = true'] as $sql) {
            expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
        }
    } finally {
        DB::statement('RESET ROLE');
    }
});

// ---------------------------------------------------------------- telas

it('Pendências: lista, destaca o que passou do 1º dia útil, confere e confirma cliente', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));     // 21/11 (sáb) → 1º dia útil 23/11 → hoje não está atrasado
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));      // 20/11 (feriado) → 1º dia útil 23/11
    registrarOnvio(fixtureOnvio('rescisao-concluida'));

    $this->travelTo('2026-11-24 10:00:00');
    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)
        ->assertSee(['SOLICITAÇÃO DE TESTE', 'Cliente a confirmar', 'Candidatos: 1086, 1087, 1088', 'passou do 1º dia útil'])
        ->assertDontSee('Aviso Indenizado')                              // concluída no Onvio
        ->assertViewHas('totais', fn ($t) => $t === ['abertas' => 2, 'nao_conferidas' => 3, 'a_confirmar' => 1])
        ->call('conferir', FERIAS)->assertSee('Aviso conferido.')
        ->call('prepararConfirmacao', CADASTRO)->set('empresaEscolhida', (string) Empresa::where('codigo', '1087')->value('id'))
        ->call('confirmarCliente')->assertSee('Cliente confirmado.')
        ->set('responsavel', 'eu')->assertSee('SOLICITAÇÃO DE TESTE')->assertDontSee('cadastro de empregado');

    expect(avisoOnvio(FERIAS))->lida->toBeTrue()->lida_por->toBe($this->ana->id);
    expect(avisoOnvio(CADASTRO))->cod_cliente->toBe('1087')->cliente_ok->toBeTrue();
});

it('visualizador vê, mas não confere nem confirma cliente', function () {
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));
    $v = User::factory()->visualizador()->create();

    Livewire::actingAs($v)->test(PendenciasOnvio::class)->assertSee('cadastro de empregado')->assertDontSee('Conferido</button>', false)
        ->call('conferir', CADASTRO)->assertForbidden();
    Livewire::actingAs($v)->test(PendenciasOnvio::class)->call('prepararConfirmacao', CADASTRO)->assertForbidden();
    expect(avisoOnvio(CADASTRO)->lida)->toBeFalse();
});

it('trocar cliente já confirmado: só gerente', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    expect(fn () => app(Avisos::class)->confirmarCliente(FERIAS, $this->sigma->id, $this->ana))->toThrow(OnvioException::class, 'só a gerência');
    app(Avisos::class)->confirmarCliente(FERIAS, $this->sigma->id, $this->gerente);
    expect(avisoOnvio(FERIAS)->cod_cliente)->toBe('888');
});

it('criar solicitação a partir do aviso: pré-preenche, vincula e confere; não cria duas', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));

    $this->actingAs($this->ana)->get(route('solicitacoes', ['onvio' => FERIAS]))->assertOk()->assertSee('A partir do aviso do Onvio');

    Livewire::withQueryParams(['onvio' => FERIAS])->actingAs($this->ana)->test(Solicitacoes::class)
        ->assertSet('form.tipo', 'ferias')
        ->assertSet('form.empresa_id', (string) $this->acme->id)
        ->assertSet('form.recebida_em', '2026-11-21')
        ->assertSet('form.canal', 'onvio')
        ->set('form.funcionario_nome', 'Funcionário Fictício')
        ->call('criar')
        ->assertSee('Solicitação registrada — prazo 23/11/2026.');

    expect(Solicitacao::sole())->onvio_id->toBe(FERIAS)->tipo->toBe('ferias');
    expect(avisoOnvio(FERIAS))->lida->toBeTrue()->lida_por->toBe($this->ana->id);

    Livewire::withQueryParams(['onvio' => FERIAS])->actingAs($this->ana)->test(Solicitacoes::class)
        ->assertSee('Este aviso do Onvio já virou esta solicitação.');
    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)->set('situacao', 'todas')->assertSee('Solicitação #'.Solicitacao::sole()->id);
});

it('sino mostra os não conferidos', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));
    app(Avisos::class)->conferir(FERIAS, $this->ana);

    Livewire::actingAs($this->ana)->test(SinoOnvio::class)
        ->assertViewHas('naoConferidos', 1)->assertSee('Admissão / Cadastro — KAPPA ALFA LTDA');
    $this->actingAs($this->ana)->get(route('rotinas.atual'))->assertRedirect();   // layout renderiza com o sino
    $this->actingAs($this->ana)->get(route('solicitacoes'))->assertOk()->assertSee('Avisos do Onvio não conferidos (1)');
});

it('importa as Data tables do n8n reprocessando os eventos; mantém a conferência; rodar de novo não duplica', function () {
    $dir = sys_get_temp_dir().'/dp-onvio-'.bin2hex(random_bytes(4));
    mkdir($dir);
    try {
        $eventos = [fixtureOnvio('ferias-tramite'), fixtureOnvio('ferias-cadastrada'), fixtureOnvio('cadastro-ambiguo'),
            fixtureOnvio('rescisao-concluida', ['onvio_id' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'message_id' => '<sem-link@x>'])];
        $solicitacoes = [
            ['onvio_id' => FERIAS, 'link' => fixtureOnvio('ferias-cadastrada')['link'], 'aberta_em' => '2026-11-21T13:00:00.000Z', 'lida' => true],
            ['onvio_id' => CADASTRO, 'link' => fixtureOnvio('cadastro-ambiguo')['link'], 'aberta_em' => '2026-11-19T12:00:00.000Z', 'lida' => false],
        ];
        file_put_contents("{$dir}/eventos.json", json_encode(['data' => array_map(fn ($e) => array_diff_key($e, ['link' => 1]), $eventos)]));
        file_put_contents("{$dir}/solicitacoes.json", json_encode($solicitacoes));
        $args = ['--eventos' => "{$dir}/eventos.json", '--solicitacoes' => "{$dir}/solicitacoes.json"];

        $this->artisan('dp:importar-onvio', $args)->expectsOutputToContain('1 evento(s) sem a solicitação correspondente')
            ->expectsOutputToContain('apague-os')->assertSuccessful();
        expect(DB::table('onvio_eventos')->count())->toBe(3);
        expect(avisoOnvio(FERIAS))->status->toBe('Nova movimentação')->lida->toBeTrue();   // ordem por data; conferência do export
        expect(avisoOnvio(CADASTRO))->aberta_em->not->toBeNull()->lida->toBeFalse();

        $this->artisan('dp:importar-onvio', $args)->assertSuccessful();
        expect(DB::table('onvio_eventos')->count())->toBe(3);
    } finally {
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
});

it('import com --conferir-concluidas não lota o sino com avisos já concluídos', function () {
    $dir = sys_get_temp_dir().'/dp-onvio-'.bin2hex(random_bytes(4));
    mkdir($dir);
    try {
        file_put_contents("{$dir}/e.json", json_encode([array_diff_key(fixtureOnvio('rescisao-concluida'), ['link' => 1])]));
        file_put_contents("{$dir}/s.json", json_encode([['onvio_id' => RESCISAO, 'link' => fixtureOnvio('rescisao-concluida')['link']]]));
        $this->artisan('dp:importar-onvio', ['--eventos' => "{$dir}/e.json", '--solicitacoes' => "{$dir}/s.json", '--conferir-concluidas' => true])->assertSuccessful();
        expect(avisoOnvio(RESCISAO)->lida)->toBeTrue();
    } finally {
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
});

it('recusa aviso com data no futuro (congelaria o aviso)', function () {
    expect(fn () => DB::transaction(fn () => registrarOnvio(fixtureOnvio('ferias-cadastrada', ['recebido_em' => '2099-01-01T00:00:00Z']))))
        ->toThrow(QueryException::class, 'futuro');
});

it('evento atrasado não sobrescreve tipo, título nem link', function () {
    registrarOnvio(fixtureOnvio('ferias-tramite', ['titulo' => 'NOVO']));
    registrarOnvio(fixtureOnvio('ferias-cadastrada', ['titulo' => 'ANTIGO', 'tipo' => 'Geral']));
    expect(avisoOnvio(FERIAS))->titulo->toBe('NOVO')->tipo->toBe('Férias')->status->toBe('Nova movimentação');
});

it('candidatos demais: não corta código no meio — fica para escolher na carteira', function () {
    foreach (range(1, 20) as $n) {
        Empresa::factory()->create(['codigo' => (string) (10000 + $n), 'razao_social' => "ZETA COMERCIO {$n}"]);
    }
    registrarOnvio(fixtureOnvio('cadastro-ambiguo', ['cliente_onvio' => 'ZETA COMERCIO LTDA']));
    expect(avisoOnvio(CADASTRO))->cod_cliente->toBeNull()->cliente_ok->toBeFalse();
});

it('chave sem message_id não depende do fuso da sessão', function () {
    $p = fixtureOnvio('ferias-cadastrada', ['message_id' => '']);
    try {
        DB::statement("SET TimeZone = 'UTC'");
        expect(registrarOnvio($p))->toBe('registrado');
        DB::statement("SET TimeZone = 'America/Sao_Paulo'");
        expect(registrarOnvio($p))->toBe('duplicado');
    } finally {
        DB::statement("SET TimeZone = 'America/Sao_Paulo'");
    }
});

it('evento desconhecido vira "Verificar"; cliente vazio fica a confirmar sem candidatos', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada', ['evento' => 'atribuicao', 'cliente_onvio' => '']));
    expect(avisoOnvio(FERIAS))->status->toBe('Verificar')->cod_cliente->toBeNull()->cliente_ok->toBeFalse();
});

it('o mesmo aviso não vira duas solicitações (duas abas)', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    $tela = fn () => Livewire::withQueryParams(['onvio' => FERIAS])->actingAs($this->ana)->test(Solicitacoes::class)
        ->set('form.funcionario_nome', 'Funcionário Fictício');
    $aba1 = $tela();
    $aba2 = $tela();
    $aba1->call('criar')->assertSee('Solicitação registrada');
    $aba2->call('criar')->assertSee('Este aviso do Onvio já virou uma solicitação no DP.');
    expect(Solicitacao::count())->toBe(1);
});

it('conferir na tela atualiza o sino do topo sem recarregar', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));

    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertViewHas('naoConferidos', 2);

    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)
        ->call('conferir', FERIAS)->assertDispatched('onvio-atualizado')
        ->call('prepararConfirmacao', CADASTRO)->set('empresaEscolhida', (string) Empresa::where('codigo', '1087')->value('id'))
        ->call('confirmarCliente')->assertDispatched('onvio-atualizado');

    // O evento chega ao sino (mesma página no navegador) e ele recalcula na hora.
    $sino->dispatch('onvio-atualizado')->assertViewHas('naoConferidos', 1)->assertDontSee('Férias');
});

it('conferir com erro não avisa o sino', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)
        ->call('conferir', str_repeat('0', 32))->assertNotDispatched('onvio-atualizado');
});

it('criar solicitação a partir do aviso avisa o sino', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    Livewire::withQueryParams(['onvio' => FERIAS])->actingAs($this->ana)->test(Solicitacoes::class)
        ->set('form.funcionario_nome', 'Funcionário Fictício')
        ->call('criar')->assertDispatched('onvio-atualizado');

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('nova')
        ->set('form.empresa_id', (string) $this->acme->id)->set('form.funcionario_nome', 'Outro')
        ->call('criar')->assertNotDispatched('onvio-atualizado');
});

it('a lista de pendências se atualiza sozinha e mostra o aviso que chegou depois de abrir a tela', function () {
    registrarOnvio(fixtureOnvio('ferias-cadastrada'));
    $tela = Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)
        ->assertSeeHtml('wire:poll.'.PendenciasOnvio::INTERVALO_POLL.'s')
        ->assertDontSee('cadastro de empregado');

    // O n8n registra um aviso novo com a tela aberta: a próxima atualização automática já o mostra.
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));
    $tela->call('$refresh')->assertSee('cadastro de empregado');
});

it('a atualização automática pausa enquanto se escolhe o cliente de um aviso', function () {
    registrarOnvio(fixtureOnvio('cadastro-ambiguo'));

    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)
        ->call('prepararConfirmacao', CADASTRO)
        ->assertDontSeeHtml('wire:poll.');
});
