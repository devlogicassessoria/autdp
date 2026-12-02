<?php

use App\Livewire\PendenciasOnvio;
use App\Models\Empresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Filtros avançados e ordenação nas Pendências do Onvio (02/12/2026). Em 23/11/2026, situação "todas":
| A Férias   · ACME (12, Ana) confirmado · Aguardando escritório · cadastrada · 20/11 10:00 · não conferido
| B Rescisão · cliente a confirmar        · Nova movimentação     · trâmite    · 22/11 23:00 (já 23/11 em UTC) · conferido
| C Admissão · SIGMA (888, Rita)          · Concluída             · concluída  · 22/11 09:00 · aberta 10/11 · conferido
*/

const AV_A = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
const AV_B = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
const AV_C = 'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC';

beforeEach(function () {
    $this->travelTo('2026-11-23 10:00:00');
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->rita = User::factory()->create(['nome' => 'Rita']);
    Empresa::factory()->create(['codigo' => '12', 'razao_social' => 'ACME ASSESSORIA', 'analista_id' => $this->ana->id]);
    Empresa::factory()->create(['codigo' => '888', 'razao_social' => 'SIGMA TELECOMUNICAÇÕES PE LTDA', 'analista_id' => $this->rita->id]);

    $aviso = fn (string $id, array $dados) => DB::table('onvio_solicitacoes')->insert($dados + [
        'onvio_id' => $id, 'link' => "https://onvio.com.br/br-portal-do-cliente/service-requesting/x?id={$id}", 'subtipo' => null,
        'titulo' => null, 'aberta_em' => null, 'cod_cliente' => null, 'cliente_ok' => false, 'lida' => true,
    ]);
    $aviso(AV_A, ['tipo' => 'Férias', 'subtipo' => 'Aviso prévio de férias', 'titulo' => 'Férias da equipe', 'cliente_onvio' => 'ACME ASSESSORIA LTDA',
        'cod_cliente' => '12', 'cliente_ok' => true, 'status' => 'Aguardando escritório', 'ultimo_evento' => 'cadastrada',
        'ultimo_evento_em' => '2026-11-20 13:00:00+00', 'aberta_em' => '2026-11-20 13:00:00+00', 'lida' => false]);
    $aviso(AV_B, ['tipo' => 'Rescisão', 'cliente_onvio' => 'Desconhecida', 'status' => 'Nova movimentação', 'ultimo_evento' => 'tramite',
        'ultimo_evento_em' => '2026-11-23 02:00:00+00']);
    $aviso(AV_C, ['tipo' => 'Admissão / Cadastro', 'cliente_onvio' => 'SIGMA', 'cod_cliente' => '888', 'cliente_ok' => true,
        'status' => 'Concluída', 'ultimo_evento' => 'concluida', 'ultimo_evento_em' => '2026-11-22 12:00:00+00', 'aberta_em' => '2026-11-10 12:00:00+00']);
});

function avisosListados(array $query = []): array
{
    return Livewire::withQueryParams($query + ['situacao' => 'todas'])->actingAs(test()->ana)->test(PendenciasOnvio::class)
        ->viewData('avisos')->pluck('onvio_id')->all();
}

function condOnvio(string $c, string $o, array $v): array
{
    return ['c' => $c, 'o' => $o, 'v' => $v];
}

it('cada operador por tipo de campo', function () {
    $ids = fn (array ...$c) => avisosListados(['f' => $c, 'ordem' => 'cliente']);

    expect($ids(condOnvio('tipo', 'em', ['Férias', 'Rescisão'])))->toBe([AV_A, AV_B])
        ->and($ids(condOnvio('tipo', 'igual', ['Inexistente'])))->toBe([AV_A, AV_B, AV_C])   // opção fora da lista: descartada
        ->and($ids(condOnvio('status', 'exceto', ['Concluída'])))->toBe([AV_A, AV_B])
        ->and($ids(condOnvio('ultimo_evento', 'igual', ['tramite'])))->toBe([AV_B])
        ->and($ids(condOnvio('cliente', 'igual', ['sigma telecomunicacoes pe ltda'])))->toBe([AV_C])
        ->and($ids(condOnvio('codigo', 'em', ['12, 888'])))->toBe([AV_A, AV_C])
        ->and($ids(condOnvio('subtipo', 'exceto', ['aviso previo de ferias'])))->toBe([AV_B, AV_C])
        ->and($ids(condOnvio('titulo', 'igual', ['férias da equipe'])))->toBe([AV_A])
        ->and($ids(condOnvio('cliente_ok', 'igual', ['nao'])))->toBe([AV_B])
        ->and($ids(condOnvio('conferido', 'igual', ['nao'])))->toBe([AV_A])
        ->and($ids(condOnvio('responsavel', 'igual', ['_vazio'])))->toBe([AV_B])
        ->and($ids(condOnvio('responsavel', 'em', [(string) $this->rita->id])))->toBe([AV_C])
        // Datas pelo dia no fuso do escritório: o evento das 23h de 22/11 conta em 22/11.
        ->and($ids(condOnvio('ultimo_evento_em', 'igual', ['22/11/2026'])))->toBe([AV_B, AV_C])
        ->and($ids(condOnvio('ultimo_evento_em', 'entre', ['2026-11-21', ''])))->toBe([AV_B, AV_C])
        ->and($ids(condOnvio('aberta_em', 'entre', ['', '2026-11-15'])))->toBe([AV_C])
        ->and($ids(condOnvio('aberta_em', 'exceto', ['20/11/2026'])))->toBe([AV_B, AV_C])
        ->and($ids(condOnvio('aberta_em', 'em', ['10/11/2026; 20/11/2026'])))->toBe([AV_A, AV_C])
        ->and($ids(condOnvio('status', 'exceto', ['Concluída']), condOnvio('cliente_ok', 'igual', ['sim'])))->toBe([AV_A]);
});

it('soma com o filtro rápido de situação e descarta campo forjado', function () {
    expect(avisosListados(['situacao' => 'abertas', 'f' => [condOnvio('tipo', 'em', ['Admissão / Cadastro', 'Férias'])]]))->toBe([AV_A]);
    Livewire::withQueryParams(['f' => [condOnvio('s.lida', 'igual', ['sim']), condOnvio('tipo', 'like', ['%'])], 'ordem' => 'link'])
        ->actingAs($this->ana)->test(PendenciasOnvio::class)->assertOk()->assertSet('f', [])->assertSet('ordem', '');
});

it('ordenação por coluna, vazios por último, e a padrão', function () {
    expect(avisosListados(['ordem' => '-ultimo_evento_em']))->toBe([AV_B, AV_C, AV_A])
        ->and(avisosListados(['ordem' => 'ultimo_evento_em']))->toBe([AV_A, AV_C, AV_B])
        ->and(avisosListados(['ordem' => 'responsavel']))->toBe([AV_A, AV_C, AV_B])
        ->and(avisosListados(['ordem' => '-responsavel']))->toBe([AV_C, AV_A, AV_B])
        ->and(avisosListados(['ordem' => 'tipo']))->toBe([AV_C, AV_A, AV_B])
        // Padrão: não concluídos primeiro, pelo tempo parado.
        ->and(avisosListados())->toBe([AV_A, AV_B, AV_C]);
});

it('atualização automática sem filtro de tipo/status não faz SELECT DISTINCT e consulta os responsáveis uma vez', function () {
    $t = Livewire::actingAs($this->ana)->test(PendenciasOnvio::class);
    $consultas = [];
    DB::listen(function ($q) use (&$consultas) {
        $consultas[] = $q->sql;
    });
    $t->call('$refresh')->assertOk();

    $distinct = array_filter($consultas, fn ($sql) => stripos($sql, 'distinct') !== false);
    $responsaveis = array_filter($consultas, fn ($sql) => str_contains($sql, '"e"."analista_id" = "u"."id"'));
    expect($distinct)->toBe([])
        ->and($responsaveis)->toHaveCount(1);

    // Com uma condição de tipo (no formulário ou aplicada), as opções são carregadas.
    $consultas = [];
    $t->set('condicoes', [['k' => 1, 'c' => 'tipo', 'o' => 'igual', 'v' => []]])->assertSeeHtml('<option value="Férias">Férias</option>');
    expect(array_filter($consultas, fn ($sql) => stripos($sql, 'distinct') !== false))->not->toBe([]);
});

it('a atualização automática mantém o rascunho do formulário e o que está aplicado', function () {
    $aplicado = [condOnvio('cliente_ok', 'igual', ['sim'])];
    $rascunho = [['k' => 1, 'c' => 'cliente_ok', 'o' => 'igual', 'v' => ['sim']], ['k' => 2, 'c' => 'titulo', 'o' => 'igual', 'v' => []]];
    $t = Livewire::withQueryParams(['situacao' => 'todas', 'f' => $aplicado])->actingAs($this->ana)->test(PendenciasOnvio::class)
        ->set('condicoes', $rascunho);
    $t->call('$refresh')->call('$refresh')
        ->assertSet('f', $aplicado)
        ->assertSet('condicoes', $rascunho)
        ->assertSee('incompleta — não aplicada', false);
    expect($t->viewData('avisos')->pluck('onvio_id')->all())->toBe([AV_A, AV_C]);
});
