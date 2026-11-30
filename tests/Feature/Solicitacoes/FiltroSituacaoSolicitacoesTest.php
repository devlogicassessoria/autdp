<?php

use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Livewire\Solicitacoes;
use App\Models\Empresa;
use App\Models\Solicitacao;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Filtro de situação com várias escolhas nas Solicitações (30/11/2026). Padrão: "em aberto"; nada escolhido = todas.
| Em 23/11/2026: Maria pendente vencida, Pedro pendente no prazo, Sem Docs sem prazo, Revisada em revisão interna,
| Fechado concluída.
*/

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id]);

    $nova = fn (array $dados) => app(CriarSolicitacao::class)->executar(new NovaSolicitacao(...$dados + [
        'tipo' => 'admissao', 'empresaId' => $this->alfa->id, 'canal' => 'email', 'recebidaEm' => '2026-11-19',
    ]), $this->gerente, '2026-11-23');

    $nova(['funcionarioNome' => 'Maria', 'recebidaEm' => '2026-11-10']);
    $nova(['funcionarioNome' => 'Pedro', 'recebidaEm' => '2026-11-23']);
    $nova(['funcionarioNome' => 'Sem Docs', 'documentacaoCompleta' => false, 'documentacaoPendente' => 'Ficha de registro']);
    $revisada = $nova(['funcionarioNome' => 'Revisada', 'recebidaEm' => '2026-11-23']);
    DB::table('solicitacoes')->where('id', $revisada->id)->update(['status' => 'revisao_interna']);
    $fechado = $nova(['funcionarioNome' => 'Fechado']);
    DB::table('solicitacoes')->where('id', $fechado->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'concluida_em' => '2026-11-20']);
});

function fsSolicitacoes(array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs(test()->ana)->test(Solicitacoes::class);
}

it('padrão continua "em aberto"; links antigos de uma situação funcionam', function () {
    fsSolicitacoes()->assertSet('situacao', 'abertas')
        ->assertSee(['Maria', 'Pedro', 'Sem Docs', 'Revisada'])->assertDontSee('Fechado');
    fsSolicitacoes(['situacao' => 'em_atraso'])->assertSet('situacao', 'em_atraso')
        ->assertSee('Maria')->assertDontSee('Pedro');
    fsSolicitacoes(['situacao' => 'todas'])->assertSet('situacao', 'todas')->assertSee(['Fechado', 'Maria']);
});

it('várias situações: OU entre elas; E com os outros filtros', function () {
    fsSolicitacoes(['situacao' => 'revisao_interna,sem_prazo'])
        ->assertSet('situacao', 'sem_prazo,revisao_interna')
        ->assertSee(['Revisada', 'Sem Docs'])->assertDontSee('Maria')->assertDontSee('Pedro')
        ->set('busca', 'revis')->assertSee('Revisada')->assertDontSee('Sem Docs');
    fsSolicitacoes(['situacao' => 'concluida,em_atraso'])
        ->assertSee(['Fechado', 'Maria'])->assertDontSee('Pedro');
});

it('status gravado inclui os vencidos (mesma regra das Rotinas)', function () {
    fsSolicitacoes(['situacao' => 'pendente'])->assertSee(['Maria', 'Pedro'])->assertDontSee('Revisada');
});

it('descarta valores inválidos e repetidos; lixo volta ao padrão', function () {
    fsSolicitacoes(['situacao' => 'pendente,xyz,pendente'])->assertSet('situacao', 'pendente');
    fsSolicitacoes(['situacao' => "x' or 1=1"])->assertSet('situacao', 'abertas')->assertDontSee('Fechado');
});

it('caixas acrescentam e retiram; nenhuma escolhida = todas; limpar volta ao padrão', function () {
    fsSolicitacoes()
        ->call('alternarSituacao', 'abertas')->assertSet('situacao', 'todas')->assertSee('Fechado')
        ->call('alternarSituacao', 'concluida')->assertSet('situacao', 'concluida')->assertSee('Fechado')->assertDontSee('Maria')
        ->call('alternarSituacao', 'em_atraso')->assertSet('situacao', 'em_atraso,concluida')->assertSee(['Fechado', 'Maria'])
        ->call('limparFiltros')->assertSet('situacao', 'abertas');
});

it('totais clicáveis: do padrão trocam; depois acrescentam e retiram; números não mudam', function () {
    $esperado = ['abertas' => 4, 'em_atraso' => 1, 'sem_prazo' => 1, 'aguardando_documentacao' => 1, 'revisao_interna' => 1];

    fsSolicitacoes()
        ->assertViewHas('totais', fn ($t) => $t === $esperado)
        ->call('alternarTotal', 'revisao_interna')->assertSet('situacao', 'revisao_interna')
        ->assertSee('Revisada')->assertDontSee('Maria')
        ->call('alternarTotal', 'em_atraso')->assertSet('situacao', 'em_atraso,revisao_interna')
        ->assertSee(['Revisada', 'Maria'])->assertDontSee('Pedro')
        ->assertSeeHtml('aria-pressed="true"')
        ->assertViewHas('totais', fn ($t) => $t === $esperado)
        ->call('alternarTotal', 'revisao_interna')->assertSet('situacao', 'em_atraso')
        ->call('alternarTotal', 'em_atraso')->assertSet('situacao', 'todas');
    expect(Solicitacao::count())->toBe(5);
});
