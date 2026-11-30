<?php

use App\Domain\Painel\ResumoPainel;
use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Livewire\Solicitacoes;
use App\Models\Empresa;
use App\Models\Solicitacao;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA LTDA', 'analista_id' => $this->bruno->id]);
});

function solicitar(Empresa $e, array $dados = [], string $hoje = '2026-11-23'): Solicitacao
{
    return app(CriarSolicitacao::class)->executar(new NovaSolicitacao(...$dados + [
        'tipo' => 'admissao', 'empresaId' => $e->id, 'funcionarioNome' => 'Fulano', 'canal' => 'email', 'recebidaEm' => '2026-11-19',
    ]), test()->gerente, $hoje);
}

it('analista registra uma solicitação pela tela e vê o prazo', function () {
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('nova')
        ->set('form.tipo', 'rescisao')
        ->set('form.empresa_id', (string) $this->alfa->id)
        ->assertSee('Padrão do cadastro (Ana)')
        ->set('form.funcionario_nome', 'João da Silva')
        ->set('form.recebida_em', '2026-11-19')
        ->assertSee('23/11/2026')
        ->call('criar')
        ->assertSee('Solicitação registrada — prazo 23/11/2026.')
        ->assertSee('Extrato FGTS p/ fins rescisórios solicitado')
        ->assertSee('Solicitação registrada (Rescisão, prazo 23/11/2026)');

    expect(Solicitacao::sole())->tipo->toBe('rescisao')->criada_por->toBe($this->ana->id)->responsavel_id->toBe($this->ana->id);
});

it('mostra o erro de validação sem gravar', function () {
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('nova')->set('form.funcionario_nome', 'X')->call('criar')
        ->assertSee('Escolha uma empresa ativa da carteira.');
    expect(Solicitacao::count())->toBe(0);
});

it('lista em aberto por prazo, com filtros de situação, tipo, busca e responsável', function () {
    $atrasada = solicitar($this->alfa, ['tipo' => 'ferias', 'funcionarioNome' => 'Maria', 'recebidaEm' => '2026-11-10']);
    solicitar($this->beta, ['funcionarioNome' => 'Pedro']);
    solicitar($this->beta, ['funcionarioNome' => 'Sem Docs', 'documentacaoCompleta' => false, 'documentacaoPendente' => 'Ficha de registro']);
    $concluida = solicitar($this->beta, ['funcionarioNome' => 'Fechado']);
    DB::table('solicitacoes')->where('id', $concluida->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'concluida_em' => '2026-11-20']);

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->assertSeeInOrder(['Maria', 'Pedro', 'Sem Docs'])       // prazo crescente; sem prazo por último
        ->assertDontSee('Fechado')
        ->assertViewHas('totais', fn ($t) => $t === ['abertas' => 3, 'em_atraso' => 1, 'sem_prazo' => 1, 'aguardando_documentacao' => 1, 'revisao_interna' => 0])
        ->set('situacao', 'em_atraso')->assertSee('Maria')->assertDontSee('Pedro')
        ->set('situacao', 'todas')->assertSee('Fechado')
        ->set('situacao', 'abertas')->set('tipo', 'ferias')->assertSee('Maria')->assertDontSee('Pedro')
        ->set('tipo', '')->set('busca', 'beta')->assertSee('Pedro')->assertDontSee('Maria')
        ->set('busca', '')->set('responsavel', 'eu')->assertSee('Maria')->assertDontSee('Pedro');
});

it('completar a documentação pela tela tira de "aguardando" e calcula o prazo', function () {
    $s = solicitar($this->alfa, ['documentacaoCompleta' => false, 'documentacaoPendente' => 'Ficha de registro']);

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->assertSee('aguardando documentação')
        ->set('form.documentacao_completa_em', '2026-11-20')
        ->assertSet('form.status', 'pendente')
        ->call('salvar')
        ->assertSee('Alterações salvas.')
        ->assertSee('Documentação completa em 20/11/2026 — prazo 23/11/2026');

    expect($s->fresh())->status->toBe('pendente')->prazo->format('Y-m-d')->toBe('2026-11-23');
});

it('marca etapas e conclui pela tela; colaborador não troca responsável', function () {
    $s = solicitar($this->alfa, ['tipo' => 'outra']);

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->assertDontSeeHtml('id="e-resp"')
        ->call('marcarEtapa', 1, true)
        ->set('form.status', 'concluida')
        ->set('form.entrega_confirmada', true)
        ->call('salvar')
        ->assertSee('Alterações salvas.')
        ->assertSee('Etapa “Enviado ao cliente” marcada');
    expect($s->fresh()->status)->toBe('concluida');

    $outra = solicitar($this->alfa);
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('abrir', $outra->id)
        ->set('form.responsavel_id', (string) $this->bruno->id)->call('salvar')
        ->assertSee('Só a gerência troca o responsável');
});

it('visualizador vê, mas não cria, não salva e não marca etapa', function () {
    $v = User::factory()->visualizador()->create();
    $s = solicitar($this->alfa);

    Livewire::actingAs($v)->test(Solicitacoes::class)->assertSee('Fulano')->assertDontSee('+ Nova solicitação')
        ->call('nova')->assertForbidden();
    Livewire::actingAs($v)->test(Solicitacoes::class)->call('abrir', $s->id)->assertSee('Somente leitura')
        ->set('form.status', 'em_andamento')->call('salvar')->assertForbidden();
    Livewire::actingAs($v)->test(Solicitacoes::class)->call('abrir', $s->id)->call('marcarEtapa', 1, true)->assertForbidden();

    expect($s->fresh()->status)->toBe('pendente');
});

it('não deixa o navegador trocar a solicitação aberta nem o modo', function () {
    $s = solicitar($this->alfa);
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('abrir', $s->id)->set('solicitacaoId', 999);
})->throws(CannotUpdateLockedPropertyException::class);

it('criar sem abrir o formulário é recusado', function () {
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('criar')->assertStatus(400);
    expect(Solicitacao::count())->toBe(0);
});

it('filtro inválido na URL é ignorado; link ?solicitacao=ID abre o painel', function () {
    $s = solicitar($this->alfa);
    Livewire::withQueryParams(['tipo' => 'xyz', 'situacao' => "x' or 1=1", 'responsavel' => 'abc'])
        ->actingAs($this->ana)->test(Solicitacoes::class)
        ->assertOk()->assertSet('tipo', '')->assertSet('situacao', 'abertas')->assertSee('Fulano');

    $this->actingAs($this->ana)->get(route('solicitacoes', ['solicitacao' => $s->id]))
        ->assertOk()->assertSeeHtml('aria-label="Solicitação selecionada"');
    auth()->logout();
    $this->get('/solicitacoes')->assertRedirect('/login');
});

it('Painel mostra as solicitações em aberto por tipo', function () {
    solicitar($this->alfa, ['tipo' => 'ferias', 'recebidaEm' => '2026-11-10']);
    solicitar($this->beta, ['tipo' => 'ferias']);
    solicitar($this->beta, ['tipo' => 'rescisao', 'documentacaoCompleta' => false, 'documentacaoPendente' => 'Aviso prévio']);

    $r = new ResumoPainel('2026-11-23');
    expect($r->solicitacoesPorTipo()['ferias'])->toBe(['abertas' => 2, 'em_atraso' => 1, 'aguardando_documentacao' => 0])
        ->and($r->solicitacoesPorTipo()['rescisao'])->toBe(['abertas' => 1, 'em_atraso' => 0, 'aguardando_documentacao' => 1])
        ->and((new ResumoPainel('2026-11-23', (string) $this->ana->id))->solicitacoesPorTipo()['ferias']['abertas'])->toBe(1);
});

it('colaborador forjando o formulário não troca empresa, recebimento, responsável nem conclui sem a etapa', function () {
    $s = solicitar($this->alfa);
    foreach ([['form.empresa_id', (string) $this->beta->id, 'Só a gerência troca a empresa'],
        ['form.recebida_em', '2026-11-20', 'Só a gerência altera a data de recebimento'],
        ['form.responsavel_id', (string) $this->bruno->id, 'Só a gerência troca o responsável']] as [$campo, $valor, $erro]) {
        Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('abrir', $s->id)->set($campo, $valor)->call('salvar')->assertSee($erro);
    }
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('abrir', $s->id)
        ->set('form.status', 'concluida')->set('form.entrega_confirmada', true)->set('form.sem_etapa_entrega', true)
        ->call('salvar')->assertSee('Só a gerência conclui sem ela');

    expect($s->fresh())->empresa_id->toBe($this->alfa->id)->status->toBe('pendente');
});

// ---------------------------------------------------------------- estado da tela sem recarregar (F5)

it('marcar etapa: a caixa sai marcada, lista e histórico atualizam e o que foi digitado não se perde', function () {
    $s = solicitar($this->alfa, ['tipo' => 'outra']);
    $total = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->count();

    $t = Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('abrir', $s->id)
        ->set('form.observacoes', 'Digitado e ainda não salvo');
    $versao = $t->get('versao');
    $antes = caixaDeEtapa($t->html(), 'marcarEtapa(1,');
    expect($antes)->not->toBeNull()->and($antes['marcada'])->toBeFalse();

    $t->call('marcarEtapa', 1, true)
        ->assertSet('mensagem', 'Etapa marcada.')
        ->assertSet('form.observacoes', 'Digitado e ainda não salvo')
        ->assertSet('versao', $versao)
        ->assertSeeHtml('<td class="num">1/'.$total.'</td>')           // coluna Etapas da lista
        ->assertSee('Etapa “Enviado ao cliente” marcada');

    $depois = caixaDeEtapa($t->html(), 'marcarEtapa(1,');
    expect($depois['marcada'])->toBeTrue()->and($depois['chave'])->not->toBe($antes['chave']);

    // Salvar em seguida não acusa conflito e a lista reflete o novo status.
    $t->set('form.status', 'em_andamento')->call('salvar')
        ->assertSet('erro', null)->assertSet('mensagem', 'Alterações salvas.')
        ->assertSeeHtml('<span class="selo s-em_andamento">Em andamento</span>');
    expect($s->fresh())->status->toBe('em_andamento')->observacoes->toBe('Digitado e ainda não salvo');
});

it('etapa recusada na solicitação: a caixa volta ao estado gravado', function () {
    $s = solicitar($this->alfa, ['tipo' => 'outra']);
    $t = Livewire::actingAs($this->ana)->test(Solicitacoes::class)->call('abrir', $s->id);
    DB::table('solicitacoes')->where('id', $s->id)->update(['status' => 'concluida', 'entrega_confirmada' => true, 'concluida_em' => '2026-11-23']);

    $t->call('marcarEtapa', 1, true)->assertSet('erro', 'Solicitação concluída: só a gerência altera as etapas.');
    expect(caixaDeEtapa($t->html(), 'marcarEtapa(1,')['marcada'])->toBeFalse();
});

it('gerente vê a empresa atual escolhida no select mesmo se ela foi desativada', function () {
    $s = solicitar($this->alfa);
    DB::table('empresas')->where('id', $this->alfa->id)->update(['ativo' => false]);

    Livewire::actingAs($this->gerente)->test(Solicitacoes::class)->call('abrir', $s->id)
        ->assertSet('form.empresa_id', (string) $this->alfa->id)
        ->assertSeeHtml('<option value="'.$this->alfa->id.'">ALFA LTDA (101)</option>');
});

it('linha aberta fica marcada como selecionada na lista', function () {
    $s = solicitar($this->alfa);
    $t = Livewire::actingAs($this->ana)->test(Solicitacoes::class);
    $t->assertDontSeeHtml('class="clicavel selecionada"');
    $t->call('abrir', $s->id)->assertSeeHtml('class="clicavel selecionada"');
});
