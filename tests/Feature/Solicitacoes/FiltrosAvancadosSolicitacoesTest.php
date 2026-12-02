<?php

use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Livewire\Solicitacoes;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Filtros avançados e ordenação nas Solicitações (02/12/2026). Em 23/11/2026 (situação "todas" nos testes):
| Maria   admissão · ALFA · e-mail · recebida 10/11 · prazo 11/11 (vencida) · Ana
| Pedro   férias   · BETA · onvio  · recebida 23/11 · prazo 24/11 · Bruno
| SemDocs admissão · ALFA · e-mail · recebida 19/11 · sem prazo (documentação incompleta) · Ana
| Fechado rescisão · BETA · e-mail · recebida 19/11 · prazo 23/11 · concluída em 20/11 · sem responsável
*/

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVIÇOS', 'analista_id' => $this->bruno->id]);

    $nova = fn (array $dados) => app(CriarSolicitacao::class)->executar(new NovaSolicitacao(...$dados + [
        'tipo' => 'admissao', 'empresaId' => $this->alfa->id, 'canal' => 'email', 'recebidaEm' => '2026-11-19',
    ]), $this->gerente, '2026-11-23');

    $this->maria = $nova(['funcionarioNome' => 'Maria', 'recebidaEm' => '2026-11-10']);
    $this->pedro = $nova(['funcionarioNome' => 'Pedro', 'tipo' => 'ferias', 'empresaId' => $this->beta->id, 'canal' => 'onvio', 'recebidaEm' => '2026-11-23']);
    $this->semDocs = $nova(['funcionarioNome' => 'SemDocs', 'documentacaoCompleta' => false, 'documentacaoPendente' => 'Ficha de registro']);
    $this->fechado = $nova(['funcionarioNome' => 'Fechado', 'tipo' => 'rescisao', 'empresaId' => $this->beta->id]);
    DB::table('solicitacoes')->where('id', $this->fechado->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'concluida_em' => '2026-11-20', 'responsavel_id' => null]);
});

function telaSolicitacoes(array $query = [], ?User $u = null)
{
    return Livewire::withQueryParams($query + ['situacao' => 'todas'])->actingAs($u ?? test()->ana)->test(Solicitacoes::class);
}

function solicitacoesListadas($tela): array
{
    return $tela->viewData('lista')->pluck('funcionario_nome')->all();
}

function condSol(string $c, string $o, array $v): array
{
    return ['c' => $c, 'o' => $o, 'v' => $v];
}

it('cada operador por tipo de campo', function () {
    $nomes = fn (array ...$c) => solicitacoesListadas(telaSolicitacoes(['f' => $c, 'ordem' => 'funcionario']));

    // texto
    expect($nomes(condSol('empresa', 'igual', ['beta servicos'])))->toBe(['Fechado', 'Pedro'])
        ->and($nomes(condSol('funcionario', 'em', ['maria; PEDRO'])))->toBe(['Maria', 'Pedro'])
        ->and($nomes(condSol('empresa_codigo', 'exceto', ['202'])))->toBe(['Maria', 'SemDocs'])
        // lista fechada
        ->and($nomes(condSol('tipo', 'igual', ['ferias'])))->toBe(['Pedro'])
        ->and($nomes(condSol('tipo', 'exceto', ['admissao'])))->toBe(['Fechado', 'Pedro'])
        ->and($nomes(condSol('canal', 'em', ['onvio'])))->toBe(['Pedro'])
        ->and($nomes(condSol('responsavel', 'igual', ['_vazio'])))->toBe(['Fechado'])
        ->and($nomes(condSol('situacao', 'em', ['em_atraso', 'concluida'])))->toBe(['Fechado', 'Maria'])
        ->and($nomes(condSol('status', 'exceto', ['concluida'])))->toBe(['Maria', 'Pedro', 'SemDocs'])
        // datas
        ->and($nomes(condSol('recebida_em', 'igual', ['19/11/2026'])))->toBe(['Fechado', 'SemDocs'])
        ->and($nomes(condSol('prazo', 'entre', ['2026-11-23', ''])))->toBe(['Fechado', 'Pedro'])
        ->and($nomes(condSol('prazo', 'entre', ['', '2026-11-11'])))->toBe(['Maria'])
        ->and($nomes(condSol('prazo', 'exceto', ['24/11/2026'])))->toBe(['Fechado', 'Maria', 'SemDocs'])
        ->and($nomes(condSol('concluida_em', 'em', ['20/11/2026, 21/11/2026'])))->toBe(['Fechado'])
        // número e sim/não
        ->and($nomes(condSol('id', 'em', [$this->maria->id.','.$this->pedro->id])))->toBe(['Maria', 'Pedro'])
        ->and($nomes(condSol('documentacao', 'igual', ['nao'])))->toBe(['SemDocs'])
        // E entre condições
        ->and($nomes(condSol('tipo', 'em', ['admissao', 'rescisao']), condSol('recebida_em', 'entre', ['2026-11-15', '2026-11-30'])))->toBe(['Fechado', 'SemDocs']);
});

it('soma com E aos filtros rápidos (padrão "em aberto")', function () {
    $t = Livewire::withQueryParams(['f' => [condSol('empresa_codigo', 'igual', ['202'])]])->actingAs($this->ana)->test(Solicitacoes::class);
    expect(solicitacoesListadas($t))->toBe(['Pedro']);
});

it('URL de ida e volta e campos forjados ignorados', function () {
    telaSolicitacoes(['f' => [condSol('prazo', 'entre', ['24/11/2026', '']), condSol('tipo', 'em', ['ferias', 'xyz'])]])
        ->assertSet('f', [condSol('prazo', 'entre', ['2026-11-24', '']), condSol('tipo', 'em', ['ferias'])])
        ->assertSee('Prazo a partir de 24/11/2026')->assertSee('Tipo em Férias');

    $t = telaSolicitacoes(['f' => [condSol('r.status', 'igual', ['x']), condSol('prazo', 'contem', ['1']), condSol('situacao', 'em', ["' OR 1=1"])],
        'ordem' => '-u.nome'])->assertOk()->assertSet('f', [])->assertSet('ordem', '');
    expect(solicitacoesListadas($t))->toHaveCount(4);
});

it('ordenação: prazo (vazios por último nos dois sentidos), responsável, situação e padrão', function () {
    expect(solicitacoesListadas(telaSolicitacoes(['ordem' => '-prazo'])))->toBe(['Pedro', 'Fechado', 'Maria', 'SemDocs'])
        ->and(solicitacoesListadas(telaSolicitacoes(['ordem' => 'prazo'])))->toBe(['Maria', 'Fechado', 'Pedro', 'SemDocs'])
        ->and(solicitacoesListadas(telaSolicitacoes(['ordem' => 'responsavel'])))->toBe(['Maria', 'SemDocs', 'Pedro', 'Fechado'])
        ->and(solicitacoesListadas(telaSolicitacoes(['ordem' => '-situacao']))[0])->toBe('Pedro')
        ->and(solicitacoesListadas(telaSolicitacoes()))->toBe(['Maria', 'Fechado', 'Pedro', 'SemDocs']);

    telaSolicitacoes()->call('ordenarPor', 'prazo')->assertSet('ordem', '-prazo')
        ->call('ordenarPor', 'prazo')->assertSet('ordem', 'prazo')
        ->call('ordenarPor', 'tipo')->assertSet('ordem', '-tipo')
        ->call('ordenarPor', 'tipo')->call('ordenarPor', 'tipo')->assertSet('ordem', '')
        ->call('ordenarPor', 'inexistente')->assertSet('ordem', '');
});

it('paginação volta à 1 ao aplicar filtro ou ordenar', function () {
    for ($i = 0; $i < 31; $i++) {
        app(CriarSolicitacao::class)->executar(new NovaSolicitacao(tipo: 'outra', empresaId: $this->alfa->id, funcionarioNome: "Extra {$i}",
            canal: 'email', recebidaEm: '2026-11-19'), $this->gerente, '2026-11-23');
    }
    telaSolicitacoes()->call('irParaPagina', 2)->assertSet('pagina', 2)
        ->call('ordenarPor', 'prazo')->assertSet('pagina', 1)
        ->call('irParaPagina', 2)
        ->set('condicoes', [['k' => 1, 'c' => 'tipo', 'o' => 'igual', 'v' => ['outra']]])->call('aplicarFiltros')
        ->assertSet('pagina', 1)->assertViewHas('total', 31);
});
