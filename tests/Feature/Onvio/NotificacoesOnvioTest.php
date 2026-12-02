<?php

use App\Domain\Onvio\Avisos;
use App\Domain\Onvio\NotificacoesOnvio;
use App\Livewire\PendenciasOnvio;
use App\Livewire\SinoOnvio;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Sino por usuário ("não vistos") e pop-up de alerta dos avisos do Onvio.
| Horários em America/Sao_Paulo; o relógio do teste está em 23/11/2026 10:00.
*/

beforeEach(function () {
    $this->seed(FeriadosSeeder::class);
    $this->travelTo('2026-11-23 10:00:00');
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->rita = User::factory()->create(['nome' => 'Rita']);
    $this->leitor = User::factory()->visualizador()->create(['nome' => 'Leitor']);
    Empresa::factory()->create(['codigo' => '12', 'razao_social' => 'ACME ASSESSORIA EMPRESARIAL', 'analista_id' => $this->ana->id]);
    // Todos começam "em dia" às 08:00.
    DB::table('usuarios')->update(['onvio_visto_em' => '2026-11-23 08:00:00-03']);
});

/** Registra um aviso pelo mesmo caminho do n8n (função do banco). */
function avisoOnvioNovo(string $id, string $em, string $evento = 'cadastrada', array $troca = []): void
{
    $payload = $troca + [
        'onvio_id' => $id,
        'evento' => $evento,
        'tipo' => 'Férias',
        'subtipo' => 'Aviso prévio de férias',
        'titulo' => 'SOLICITAÇÃO DE TESTE',
        'cliente_onvio' => 'ACME ASSESSORIA EMPRESARIAL LTDA',
        'recebido_em' => $em,
        'link' => "https://onvio.com.br/br-portal-do-cliente/service-requesting/vacation/prior-notice?id={$id}",
        'assunto' => 'Aviso do Onvio',
        'message_id' => '<'.$id.'-'.$evento.'-'.md5($em).'@exemplo.invalid>',
    ];
    DB::selectOne('SELECT registrar_evento_onvio(?::jsonb) AS r', [json_encode($payload)]);
}

const AVISO_A = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
const AVISO_B = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
const AVISO_C = 'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC';

function naoVistos(User $u): int
{
    return app(NotificacoesOnvio::class)->contarNaoVistos($u);
}

// ---------------------------------------------------------------- contador por usuário

it('o número do sino conta só os avisos com evento depois do visto do usuário', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T07:00:00-03:00');   // antes do visto
    avisoOnvioNovo(AVISO_B, '2026-11-23T09:00:00-03:00');
    avisoOnvioNovo(AVISO_C, '2026-11-23T09:30:00-03:00');

    Livewire::actingAs($this->ana)->test(SinoOnvio::class)
        ->assertViewHas('naoVistos', 2)->assertViewHas('naoConferidos', 3)
        ->assertSeeHtml('aria-label="Avisos novos do Onvio: 2"');

    // Nova movimentação num aviso já visto volta a contar.
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:45:00-03:00', 'tramite');
    expect(naoVistos($this->ana))->toBe(3);
});

it('abrir a tela do Onvio zera o número só para quem abriu', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class);

    expect(naoVistos($this->ana))->toBe(0)->and(naoVistos($this->rita))->toBe(1);
    Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertViewHas('naoVistos', 0)->assertDontSeeHtml('class="contador"');
    Livewire::actingAs($this->rita)->test(SinoOnvio::class)->assertViewHas('naoVistos', 1)->assertSeeHtml('class="contador"');
});

it('clicar no sino zera o número só para quem clicou e fecha o pop-up', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    Livewire::actingAs($this->ana)->test(SinoOnvio::class)
        ->assertSet('alertaAberto', true)
        ->call('marcarVisto')
        ->assertSet('alertaAberto', false)->assertViewHas('naoVistos', 0)->assertDontSeeHtml('data-alerta-onvio');

    expect(naoVistos($this->rita))->toBe(1);
});

it('aviso recebido antes do clique e registrado depois (atraso do n8n) continua contando', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    $this->travelTo('2026-11-23 10:05:00');
    app(NotificacoesOnvio::class)->marcarVisto($this->ana);

    // E-mail das 09:40 que o n8n só gravou depois do clique das 10:05.
    avisoOnvioNovo(AVISO_B, '2026-11-23T09:40:00-03:00');
    expect(naoVistos($this->ana))->toBe(1);
});

it('sem avisos, visualizar não mexe no visto; o visto nunca volta para trás', function () {
    app(NotificacoesOnvio::class)->marcarVisto($this->ana);
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:59:00-03:00');   // gravado depois, com e-mail de antes do clique
    expect(naoVistos($this->ana))->toBe(1);

    app(NotificacoesOnvio::class)->marcarVisto($this->ana);
    expect(naoVistos($this->ana))->toBe(0);
    avisoOnvioNovo(AVISO_B, '2026-11-23T09:30:00-03:00');   // fora de ordem: mais antigo que o visto
    app(NotificacoesOnvio::class)->marcarVisto($this->ana);
    expect(DB::table('usuarios')->where('id', $this->ana->id)->value('onvio_visto_em'))->toStartWith('2026-11-23 09:59');
});

it('usuário sem visto começa em dia no primeiro acesso (não mostra a carteira toda)', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    $novo = User::factory()->create();
    expect(DB::table('usuarios')->where('id', $novo->id)->value('onvio_visto_em'))->toBeNull();

    Livewire::actingAs($novo)->test(SinoOnvio::class)->assertViewHas('naoVistos', 0)->assertSet('alertaAberto', false);
    expect(DB::table('usuarios')->where('id', $novo->id)->value('onvio_visto_em'))->not->toBeNull();
});

it('"Conferido" não depende do visto e o visto não confere nada', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    avisoOnvioNovo(AVISO_B, '2026-11-23T09:10:00-03:00');

    app(NotificacoesOnvio::class)->marcarVisto($this->ana);
    expect(DB::table('onvio_solicitacoes')->where('lida', false)->count())->toBe(2);
    Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)->assertSee('Não conferidas')
        ->call('conferir', AVISO_A)->assertDispatched('onvio-atualizado');

    // Conferir não muda o número de quem ainda não viu.
    expect(naoVistos($this->rita))->toBe(2);
    Livewire::actingAs($this->rita)->test(SinoOnvio::class)->assertViewHas('naoConferidos', 1)->assertViewHas('naoVistos', 2);
});

it('visualizador segue a mesma regra do sino', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    Livewire::actingAs($this->leitor)->test(SinoOnvio::class)->assertViewHas('naoVistos', 1)->assertSet('alertaAberto', true)
        ->call('marcarVisto')->assertViewHas('naoVistos', 0);
    expect(naoVistos($this->ana))->toBe(1);
});

// ---------------------------------------------------------------- pop-up de alerta

it('pop-up aparece com aviso novo, com tipo, cliente, evento e horário (sem o título)', function () {
    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)
        ->assertSet('alertaAberto', false)->assertSeeHtml('wire:poll.'.SinoOnvio::INTERVALO_POLL.'s');

    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00', 'tramite', ['tipo' => 'Rescisão']);
    $sino->call('$refresh')
        ->assertSet('alertaAberto', true)
        ->assertSeeHtml('data-alerta-onvio')
        ->assertSee('1 aviso novo do Onvio')
        ->assertSee('Rescisão — ACME ASSESSORIA EMPRESARIAL LTDA')
        ->assertDontSee('SOLICITAÇÃO DE TESTE')   // título pode ter nome de empregado
        ->assertSee('Nova movimentação')->assertSee('23/11 09:00')
        ->assertSee('Ver no Onvio')->assertSee('Fechar')
        ->assertSeeHtml(e(route('onvio', ['onvio' => AVISO_A])));
});

it('pop-up é anunciado sem roubar o foco e o Esc só vale com o foco dentro dele', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSet('alertaAberto', true)
        ->assertSeeHtml('role="alert"')
        ->assertDontSeeHtml('alertdialog')->assertDontSeeHtml('$refs.ir')->assertDontSeeHtml('$nextTick')->assertDontSeeHtml('tabindex')
        ->assertSeeHtml('@keydown.escape.stop="fechar()"')->assertDontSeeHtml('keydown.escape.window');
});

it('pop-up mostra até 3 avisos e o total', function () {
    Livewire::actingAs($this->ana)->test(SinoOnvio::class);   // primeira tela da sessão, sem novos
    foreach (['A', 'B', 'C', 'D'] as $i => $l) {
        avisoOnvioNovo(str_repeat($l, 32), sprintf('2026-11-23T09:%02d:00-03:00', $i * 10), 'cadastrada', ['cliente_onvio' => "CLIENTE {$l}"]);
    }

    Livewire::actingAs($this->ana)->test(SinoOnvio::class)
        ->assertSee('4 avisos novos do Onvio')->assertSee('CLIENTE D')->assertSee('CLIENTE B')->assertDontSeeHtml('CLIENTE A</a>')
        ->assertSee('e mais 1')->assertSee('Cadastrada')
        ->assertSeeHtml(e(route('onvio', ['situacao' => 'nao_conferidas'])));
});

it('pop-up não repete os mesmos avisos depois de mostrado ou fechado; reaparece com aviso mais novo', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSet('alertaAberto', true);
    // Continua aberto nas atualizações automáticas até a pessoa fechar.
    $sino->call('$refresh')->assertSet('alertaAberto', true);
    $sino->call('fecharAlerta')->assertSet('alertaAberto', false)->assertDontSeeHtml('data-alerta-onvio');
    $sino->call('$refresh')->assertSet('alertaAberto', false);

    // Outra tela na mesma sessão: já mostrado, não repete (o número continua).
    Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSet('alertaAberto', false)->assertViewHas('naoVistos', 1);

    // Aviso mais novo: reaparece só com ele.
    avisoOnvioNovo(AVISO_B, '2026-11-23T09:30:00-03:00', 'concluida', ['cliente_onvio' => 'OUTRO CLIENTE']);
    $sino->call('$refresh')->assertSet('alertaAberto', true)
        ->assertSee('1 aviso novo do Onvio')->assertSee('OUTRO CLIENTE')->assertSee('Concluída')
        ->assertDontSeeHtml('ACME ASSESSORIA EMPRESARIAL LTDA</a>');
});

it('com o pop-up aberto, aviso que chega entra nele', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSee('1 aviso novo do Onvio');

    avisoOnvioNovo(AVISO_B, '2026-11-23T09:30:00-03:00');
    $sino->call('$refresh')->assertSee('2 avisos novos do Onvio');
});

it('primeira tela da sessão mostra o pop-up se houver não vistos; a seguinte não', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    $this->actingAs($this->ana)->get(route('solicitacoes'))->assertOk()
        ->assertSee('data-alerta-onvio', false)->assertSee('1 aviso novo do Onvio');
    $this->actingAs($this->ana)->get(route('solicitacoes'))->assertOk()
        ->assertDontSee('data-alerta-onvio', false)->assertSee('Avisos novos do Onvio: 1');
});

it('sem não vistos, a primeira tela da sessão não mostra pop-up', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T07:00:00-03:00');
    $this->actingAs($this->ana)->get(route('solicitacoes'))->assertOk()->assertDontSee('data-alerta-onvio', false);
});

it('abrir a tela do Onvio pelo pop-up conta como visualizado e não mostra o pop-up lá', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    $this->actingAs($this->ana)->get(route('onvio'))->assertOk()
        ->assertDontSee('data-alerta-onvio', false)->assertSee('Avisos novos do Onvio: 0');
    expect(naoVistos($this->ana))->toBe(0)->and(naoVistos($this->rita))->toBe(1);
});

it('visualizado em outra aba fecha o pop-up aberto na próxima atualização', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSet('alertaAberto', true);

    app(NotificacoesOnvio::class)->marcarVisto($this->ana);
    $sino->call('$refresh')->assertSet('alertaAberto', false);
});

it('quem está na tela do Onvio fica em dia a cada atualização automática dela', function () {
    $tela = Livewire::actingAs($this->ana)->test(PendenciasOnvio::class)
        ->assertSeeHtml('wire:poll.'.PendenciasOnvio::INTERVALO_POLL.'s');

    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    expect(naoVistos($this->ana))->toBe(1);

    $tela->call('$refresh');   // o que o wire:poll faz
    expect(naoVistos($this->ana))->toBe(0)->and(naoVistos($this->rita))->toBe(1);
});

it('o sino na tela do Onvio não abre o pop-up mesmo se atualizar antes da lista', function () {
    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class, ['naTelaOnvio' => true])->assertSet('alertaAberto', false);
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');

    $sino->call('$refresh')->assertSet('alertaAberto', false)->assertViewHas('naoVistos', 0);
    expect(naoVistos($this->ana))->toBe(0);
    // Fora da tela do Onvio, o aviso seguinte abre o pop-up normalmente.
    avisoOnvioNovo(AVISO_B, '2026-11-23T09:30:00-03:00');
    Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSet('naTelaOnvio', false)->assertSet('alertaAberto', true);
});

it('o sino lê o visto do usuário uma vez por atualização', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertSet('alertaAberto', true);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $sino->call('$refresh');
    $leituras = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'onvio_visto_em') && str_starts_with(ltrim($q['query']), 'select'));
    DB::disableQueryLog();

    expect($leituras)->toHaveCount(1);
});

it('o evento onvio-atualizado continua atualizando o sino', function () {
    avisoOnvioNovo(AVISO_A, '2026-11-23T09:00:00-03:00');
    $sino = Livewire::actingAs($this->ana)->test(SinoOnvio::class)->assertViewHas('naoConferidos', 1);
    app(Avisos::class)->conferir(AVISO_A, $this->ana);
    $sino->dispatch('onvio-atualizado')->assertViewHas('naoConferidos', 0)->assertViewHas('naoVistos', 1);
});
