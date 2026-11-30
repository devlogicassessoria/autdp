<?php

use App\Domain\Acessorias\AlertaConferencia;
use App\Domain\Acessorias\SituacaoConferencia;
use App\Domain\Competencias\AbrirCompetencia;
use App\Jobs\AtualizarConferenciaAcessorias;
use App\Livewire\ConferenciaAcessorias;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
| Tela /acessorias (§6c): somente leitura, CNPJ/CPF oculto para o visualizador (§6b), atualização manual só da gerência.
| A fotografia é gravada direto no banco: a tela nunca chama a API do Acessórias. Documentos fictícios.
*/

const TELA_ACS_DOC_A = '11111111000111';
const TELA_ACS_DOC_B = '22222222000122';
const TELA_ACS_DOC_A_FMT = '11.111.111/0001-11';

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-24 10:00:00');
    Http::preventStrayRequests();

    $this->gerente = User::factory()->gerente()->create(['nome' => 'GERENTE G']);
    $this->colaborador = User::factory()->create(['nome' => 'ANALISTA A']);
    $this->outraAnalista = User::factory()->create(['nome' => 'ANALISTA B']);
    $this->visualizador = User::factory()->visualizador()->create();

    $this->a = Empresa::factory()->create(['razao_social' => 'EMPRESA ALFA', 'documento' => TELA_ACS_DOC_A, 'analista_id' => $this->colaborador->id]);
    $this->b = Empresa::factory()->create(['razao_social' => 'EMPRESA BETA', 'documento' => TELA_ACS_DOC_B, 'analista_id' => $this->outraAnalista->id]);

    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-24');
    DB::table('registros')->where(['competencia_id' => $this->competencia->id, 'empresa_id' => $this->a->id, 'servico_codigo' => 'folha'])
        ->update(['status' => 'concluida', 'data_conclusao' => '2026-11-20', 'entrega_confirmada' => true]);

    // Fotografia: A folha enviada (em dia); A fgts "Atrasada!" (aberto nos dois + alerta); B folha enviada e aberta no DP.
    $this->sinc = telaAcsSincronizacao('2026-11-01', 'concluida', $this->gerente->id, '2026-11-24 08:00:00');
    foreach ([$this->a, $this->b] as $e) {
        DB::table('acessorias_consultas')->insert(['competencia' => '2026-11-01', 'empresa_id' => $e->id, 'documento' => $e->documento,
            'sincronizacao_id' => $this->sinc, 'consultado_em' => '2026-11-24 08:01:00', 'resultado' => 'ok']);
    }
    telaAcsEntrega($this->a, 'folha', 'RecibodePagamento', 'Ent. antecipada', '2026-11-20', true);
    telaAcsEntrega($this->a, 'fgts', 'GUIA FGTS', 'Atrasada!');
    telaAcsEntrega($this->b, 'folha', 'RecibodePagamento', 'Ent. antecipada', '2026-11-21');
});

function telaAcsSincronizacao(string $competencia, string $situacao, ?int $usuario, string $inicio, ?string $erro = null): int
{
    return DB::table('acessorias_sincronizacoes')->insertGetId([
        'competencia' => $competencia,
        'origem' => $usuario === null ? 'agendada' : 'manual',
        'disparada_por' => $usuario,
        'iniciada_em' => $inicio,
        'concluida_em' => $situacao === 'em_andamento' ? null : date('Y-m-d H:i:s', strtotime($inicio) + 300),
        'situacao' => $situacao,
        'empresas_consultadas' => 2,
        'entregas_lidas' => 3,
        'mensagem_erro' => $erro,
    ]);
}

function telaAcsEntrega(Empresa $empresa, string $servico, string $obrigacao, string $status, ?string $enviado = null, bool $lida = false, string $competencia = '2026-11-01'): void
{
    DB::table('acessorias_entregas')->insert([
        'competencia' => $competencia, 'empresa_id' => $empresa->id, 'servico_codigo' => $servico, 'obrigacao' => $obrigacao,
        'status_acs' => $status, 'prazo_tecnico' => '2026-12-19', 'atraso_a_partir' => '2026-12-24', 'enviado_em' => $enviado,
        'finalizado_em' => $enviado ? $enviado.' 10:00:00' : null, 'guia_lida' => $lida,
        'sincronizacao_id' => test()->sinc, 'consultado_em' => '2026-11-24 08:01:00',
    ]);
}

/** Contagem + checksum das tabelas que a tela nunca pode alterar. */
function telaAcsFotografiaDoBanco(): array
{
    $out = [];
    foreach (['registros', 'registro_etapas', 'historico', 'solicitacoes', 'empresas', 'competencias',
        'acessorias_sincronizacoes', 'acessorias_consultas', 'acessorias_entregas'] as $tabela) {
        $out[$tabela] = (array) DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS h FROM {$tabela} t");
    }

    return $out;
}

// ---------------------------------------------------------------- acesso

it('abre para gerente, colaborador e visualizador ativos, com link no menu', function (string $papel) {
    $usuario = match ($papel) {
        'gerente' => $this->gerente,
        'colaborador' => $this->colaborador,
        'visualizador' => $this->visualizador,
    };

    $this->actingAs($usuario)->get('/acessorias')->assertOk()
        ->assertSee('Conferência com o Acessórias')
        ->assertSee('href="'.route('acessorias').'"', false)
        ->assertSee('EMPRESA ALFA');
})->with(['gerente', 'colaborador', 'visualizador']);

it('bloqueia usuário inativo e visitante', function () {
    $inativo = User::factory()->inativo()->create();

    $this->actingAs($inativo)->get('/acessorias')->assertRedirect(route('login'));
    auth()->logout();
    $this->get('/acessorias')->assertRedirect(route('login'));
});

it('CNPJ/CPF aparece para gerente e colaborador e não vai no HTML do visualizador', function () {
    foreach ([$this->gerente, $this->colaborador] as $u) {
        $this->actingAs($u)->get('/acessorias')->assertOk()->assertSee(TELA_ACS_DOC_A_FMT);
    }

    $html = $this->actingAs($this->visualizador)->get('/acessorias')->assertOk()->getContent();
    expect($html)->not->toContain(TELA_ACS_DOC_A_FMT)
        ->not->toContain(TELA_ACS_DOC_A)
        ->not->toContain(TELA_ACS_DOC_B)
        ->not->toContain('22.222.222/0002-22');
    Livewire::actingAs($this->visualizador)->test(ConferenciaAcessorias::class)
        ->assertDontSee(TELA_ACS_DOC_A)->assertDontSee(TELA_ACS_DOC_A_FMT)->assertDontSee(TELA_ACS_DOC_B);
});

// ---------------------------------------------------------------- conteúdo, filtros e contadores

it('mostra as colunas por origem, o atraso do Acessórias com rótulo próprio e o link para Rotinas', function () {
    $registro = DB::table('registros')->where(['competencia_id' => $this->competencia->id, 'empresa_id' => $this->a->id, 'servico_codigo' => 'folha'])->value('id');

    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)
        ->assertSet('competencia', '2026-11')
        ->assertSeeInOrder(['[DP]', '[Acessórias]', 'Conferência'])
        ->assertSee('Prazo interno')->assertSee('Prazo técnico')->assertSee('Atraso a partir de')->assertSee('Guia lida')
        ->assertSee('Atrasada no Acessórias')
        ->assertSee('Atrasada!')
        ->assertSee('19/12/2026')       // prazo técnico (informativo)
        ->assertSee('20/11/2026')       // conclusão e envio
        ->assertSee('Enviado no Acessórias, aberto no DP')
        ->assertDontSee('selo s-em_atraso', false)   // ninguém está em atraso interno em 24/11
        ->assertSee(route('rotinas', ['competencia' => $this->competencia->id, 'atividade' => $registro]), false);
});

it('colaborador não recebe link para Rotinas de atividade fora da carteira (decisão 30/11/2026)', function () {
    $daA = DB::table('registros')->where(['competencia_id' => $this->competencia->id, 'empresa_id' => $this->a->id, 'servico_codigo' => 'folha'])->value('id');
    $daB = DB::table('registros')->where(['competencia_id' => $this->competencia->id, 'empresa_id' => $this->b->id, 'servico_codigo' => 'folha'])->value('id');
    $link = fn ($id) => route('rotinas', ['competencia' => $this->competencia->id, 'atividade' => $id]);

    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)
        ->assertSee('EMPRESA BETA')                          // a conferência continua mostrando tudo
        ->assertSee($link($daA), false)
        ->assertDontSee($link($daB), false)
        ->assertSee('fora da sua carteira');

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSee($link($daB), false)
        ->assertDontSee('fora da sua carteira');
});

it('contadores por situação e alerta; clicar filtra a tabela', function () {
    $tela = Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class);

    expect($tela->viewData('porSituacao')[SituacaoConferencia::EM_DIA])->toBe(1)
        ->and($tela->viewData('porSituacao')[SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP])->toBe(1)
        ->and($tela->viewData('porSituacao')[SituacaoConferencia::ABERTO_NOS_DOIS])->toBe(1)
        ->and($tela->viewData('porAlerta')[AlertaConferencia::ACS_ATRASADA])->toBe(1);

    $tela->call('filtrarSituacao', SituacaoConferencia::EM_DIA)
        ->assertSet('situacao', SituacaoConferencia::EM_DIA)
        ->assertSee('EMPRESA ALFA')->assertDontSee('EMPRESA BETA')
        ->assertViewHas('total', 1);
    // Contadores não mudam com o filtro de situação.
    expect($tela->viewData('porSituacao')[SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP])->toBe(1);

    $tela->call('filtrarSituacao', SituacaoConferencia::EM_DIA)->assertSet('situacao', '');   // segundo clique limpa

    $tela->call('filtrarAlerta', AlertaConferencia::ACS_ATRASADA)
        ->assertViewHas('total', 1)
        ->assertSee('EMPRESA ALFA')->assertDontSee('EMPRESA BETA');
});

it('filtra por serviço, situação, alerta e analista, e descarta filtro inválido', function () {
    $tela = Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class);

    $tela->set('servico', 'fgts');
    expect(collect($tela->viewData('linhas'))->pluck('servico')->unique()->all())->toBe(['fgts'])
        ->and($tela->viewData('porSituacao')[SituacaoConferencia::EM_DIA])->toBe(0);   // contadores seguem o serviço

    $tela->call('limparFiltros')->set('analista', (string) $this->outraAnalista->id)
        ->assertSee('EMPRESA BETA')->assertDontSee('EMPRESA ALFA');

    $tela->call('limparFiltros')->set('situacao', SituacaoConferencia::ABERTO_NOS_DOIS)->assertViewHas('total', 1);
    $tela->call('limparFiltros')->set('alerta', AlertaConferencia::GUIA_NAO_LIDA)->assertViewHas('total', 0)
        ->assertSee('Nenhuma linha com esses filtros.');

    $tela->call('limparFiltros')->set('servico', 'dctf')->assertSet('servico', '')
        ->set('situacao', 'qualquer')->assertSet('situacao', '')
        ->set('analista', 'x')->assertSet('analista', '');
});

it('competência padrão é a aberta mais antiga; URL inválida volta ao padrão', function () {
    app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-11-24');

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->assertSet('competencia', '2026-11');
    Livewire::withQueryParams(['competencia' => '2026-13'])->actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSet('competencia', '2026-11');
    Livewire::withQueryParams(['competencia' => '2026-12'])->actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSet('competencia', '2026-12')->assertSee('Ainda não consultado no Acessórias');
});

it('competência padrão é a em entrega (mês anterior) quando já foi consultada no Acessórias', function () {
    $this->travelTo('2026-11-25 10:00:00');
    telaAcsSincronizacao('2026-10-01', 'concluida', null, '2026-11-25 07:00:00');

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSet('competencia', '2026-10')
        ->assertSee('Competência 10/2026 (em entrega)');
});

it('sem consulta da competência em entrega, o padrão continua a aberta mais antiga e o seletor oferece a em entrega', function () {
    $this->travelTo('2026-11-25 10:00:00');

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSet('competencia', '2026-11')
        ->assertSeeHtml('<option value="2026-10">Competência 10/2026 (em entrega)</option>');
});

it('competência sem registros no DP mostra o que houver na fotografia', function () {
    $this->sinc = telaAcsSincronizacao('2026-10-01', 'concluida', null, '2026-11-24 07:00:00');
    telaAcsEntrega($this->b, 'fgts', 'GUIA FGTS', 'Pendente', competencia: '2026-10-01');

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->set('competencia', '2026-10')
        ->assertSee('10/2026 (em entrega) (sem registros no DP)')
        ->assertSee('ainda não foi aberta no DP')
        ->assertSee('Agendada')
        ->assertSee('EMPRESA BETA')->assertDontSee('EMPRESA ALFA')
        ->assertSee('Sem registro no DP nesta competência')
        ->assertSee('Fora da carteira');
});

// ---------------------------------------------------------------- sincronização

it('cabeçalho mostra a última sincronização: data, origem, quem pediu e situação', function () {
    Livewire::actingAs($this->visualizador)->test(ConferenciaAcessorias::class)
        ->assertSee('24/11/2026 08:00')
        ->assertSee('Manual — pedida por GERENTE G')
        ->assertSee('Concluída')
        ->assertDontSee('Ainda não consultado no Acessórias')
        ->assertDontSee('Mensagem técnica');
});

it('sem sincronização: aviso "Ainda não consultado no Acessórias"', function () {
    DB::table('acessorias_entregas')->delete();
    DB::table('acessorias_consultas')->delete();
    DB::table('acessorias_sincronizacoes')->delete();

    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)
        ->assertSee('Ainda não consultado no Acessórias')
        ->assertSee('Empresa ainda não consultada no Acessórias');   // motivo de "verificar"
});

it('última sincronização que falhou mostra a mensagem técnica', function () {
    telaAcsSincronizacao('2026-11-01', 'falhou', null, '2026-11-24 09:00:00', 'Acessórias recusou o token (HTTP 401).');

    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)
        ->assertSee('24/11/2026 09:00')
        ->assertSee('Agendada')
        ->assertSee('Falhou')
        ->assertSee('Mensagem técnica: Acessórias recusou o token (HTTP 401).');
});

it('em andamento: indica, acompanha com poll de 20 s e não despacha outra', function () {
    Queue::fake();
    $sem = Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class);
    expect($sem->html())->not->toContain('wire:poll');

    telaAcsSincronizacao('2026-11-01', 'em_andamento', $this->gerente->id, '2026-11-24 09:55:00');
    $tela = Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSee('Em andamento')
        ->assertSee('a tela se atualiza sozinha');
    expect($tela->html())->toContain('wire:poll.20s');

    $tela->call('atualizar')->assertSee('Já existe uma atualização em andamento');
    Queue::assertNothingPushed();
});

// ---------------------------------------------------------------- atualizar agora

it('botão "Atualizar agora" só aparece para a gerência', function () {
    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->assertSee('Atualizar agora');
    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)->assertDontSee('Atualizar agora');
    Livewire::actingAs($this->visualizador)->test(ConferenciaAcessorias::class)->assertDontSee('Atualizar agora');
});

it('gerente despacha o job da competência escolhida', function () {
    Queue::fake();

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->set('competencia', '2026-10')
        ->call('atualizar')
        ->assertSee('Atualização pedida; pode levar alguns minutos.');

    Queue::assertPushed(AtualizarConferenciaAcessorias::class, fn ($job) => $job->competencia === '2026-10-01' && $job->usuario->is($this->gerente));
    Queue::assertPushed(AtualizarConferenciaAcessorias::class, 1);
});

it('segundo clique com o job ainda na fila: avisa que já existe atualização pedida e não enfileira outro', function () {
    Queue::fake();

    $tela = Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->call('atualizar')
        ->assertSee('Atualização pedida; pode levar alguns minutos.');

    // O lock do ShouldBeUnique descarta o 2º dispatch em silêncio: a tela não pode dizer "pedida".
    $tela->call('atualizar')
        ->assertSee('Já existe uma atualização pedida para esta competência.')
        ->assertDontSee('Atualização pedida; pode levar alguns minutos.');
    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->call('atualizar')
        ->assertSee('Já existe uma atualização pedida para esta competência.');

    Queue::assertPushed(AtualizarConferenciaAcessorias::class, 1);

    // Outra competência não é afetada.
    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->set('competencia', '2026-10')->call('atualizar')
        ->assertSee('Atualização pedida; pode levar alguns minutos.');
    Queue::assertPushed(AtualizarConferenciaAcessorias::class, 2);
});

it('job pendente na fila em banco (mesmo sem lock): avisa que já existe atualização pedida', function () {
    config()->set('queue.default', 'database');

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->call('atualizar')
        ->assertSee('Atualização pedida; pode levar alguns minutos.');
    expect(DB::table('jobs')->count())->toBe(1);

    // Lock expirado/perdido (ex.: cache limpo), job ainda na fila: a tela confere a fila.
    Cache::lock(UniqueLock::getKey(new AtualizarConferenciaAcessorias('2026-11', $this->gerente)))->forceRelease();

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->call('atualizar')
        ->assertSee('Já existe uma atualização pedida para esta competência.');
    expect(DB::table('jobs')->count())->toBe(1);
});

it('colaborador e visualizador recebem 403 ao chamar a ação direto', function (string $papel) {
    Queue::fake();
    $usuario = $papel === 'colaborador' ? $this->colaborador : $this->visualizador;

    Livewire::actingAs($usuario)->test(ConferenciaAcessorias::class)->call('atualizar')->assertForbidden();

    Queue::assertNothingPushed();
})->with(['colaborador', 'visualizador']);

it('job parado na fila há mais de 10 minutos: aviso de fila parada', function () {
    config()->set('queue.default', 'database');

    $tela = Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->call('atualizar');
    expect(DB::table('jobs')->count())->toBe(1);
    $tela->assertSee('Atualização na fila desde')->assertDontSee('fila parada?');
    expect($tela->html())->toContain('wire:poll.20s');

    $this->travel(11)->minutes();
    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)
        ->assertSee('A atualização ainda não começou (fila parada?) — avise o suporte');

    // Job de outra competência não conta.
    Livewire::actingAs($this->colaborador)->test(ConferenciaAcessorias::class)->set('competencia', '2026-10')
        ->assertDontSee('fila parada?')->assertDontSee('Atualização na fila');
});

// ---------------------------------------------------------------- somente leitura

it('a tela não chama a API e não altera registros, histórico nem a fotografia', function () {
    Queue::fake();
    $antes = telaAcsFotografiaDoBanco();

    foreach ([$this->gerente, $this->colaborador, $this->visualizador] as $u) {
        $this->actingAs($u)->get('/acessorias')->assertOk();
        $this->actingAs($u)->get('/acessorias?competencia=2026-10&servico=fgts')->assertOk();
        Livewire::actingAs($u)->test(ConferenciaAcessorias::class)
            ->call('filtrarSituacao', SituacaoConferencia::EM_DIA)
            ->call('filtrarAlerta', AlertaConferencia::ACS_ATRASADA)
            ->set('analista', (string) $this->colaborador->id)
            ->call('limparFiltros')
            ->set('competencia', '2026-09');
    }
    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)->call('atualizar');

    expect(telaAcsFotografiaDoBanco())->toBe($antes);
    Http::assertNothingSent();
});
