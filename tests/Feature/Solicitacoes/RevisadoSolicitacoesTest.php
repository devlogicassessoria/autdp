<?php

use App\Domain\Solicitacoes\AlteracaoSolicitacao;
use App\Domain\Solicitacoes\AtualizarSolicitacao;
use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\MarcarEtapaSolicitacao;
use App\Domain\Solicitacoes\MarcarRevisadoSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Domain\Solicitacoes\SolicitacaoException;
use App\Livewire\Solicitacoes;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Check "Revisado" nas solicitações (02/12/2026, regras §3 e §5): só em revisão interna, por quem pode editar;
| concluir a partir da revisão exige "Revisado" (inclusive gerente); devolver/reentrar limpa; concluir mantém.
*/

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->visualizador = User::factory()->visualizador()->create(['nome' => 'Vera']);
    $this->empresa = Empresa::factory()->create(['analista_id' => $this->ana->id]);
});

function rdsCriar(): Solicitacao
{
    return app(CriarSolicitacao::class)->executar(new NovaSolicitacao(
        tipo: 'ferias', empresaId: test()->empresa->id, funcionarioNome: 'Fulano de Tal', canal: 'onvio', recebidaEm: '2026-11-19',
    ), test()->gerente, '2026-11-23');
}

function rdsEditar(Solicitacao $s, User $u, array $dados = []): bool
{
    $s->refresh();

    return app(AtualizarSolicitacao::class)->executar($s->id, $u, new AlteracaoSolicitacao(...$dados + [
        'versao' => AtualizarSolicitacao::versao($s->id),
        'status' => $s->status,
        'funcionarioNome' => $s->funcionario_nome,
        'canal' => $s->canal,
        'titulo' => $s->titulo,
        'observacoes' => $s->observacoes,
        'documentacaoPendente' => $s->documentacao_pendente,
        'documentacaoCompletaEm' => $s->documentacao_completa_em?->format('Y-m-d'),
        'responsavelId' => $s->responsavel_id,
    ]), '2026-11-23');
}

function rdsConcluir(Solicitacao $s, User $u, array $dados = []): bool
{
    return rdsEditar($s, $u, $dados + ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]);
}

function rdsEmRevisao(Solicitacao $s, User $u): Solicitacao
{
    $ordem = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($s->id, $ordem, true, $u);
    rdsEditar($s, $u, ['status' => 'revisao_interna']);

    return $s->fresh();
}

function rdsRevisado(Solicitacao $s, User $u, bool $revisado = true): bool
{
    return app(MarcarRevisadoSolicitacao::class)->executar($s->id, $revisado, $u);
}

it('marcar e desmarcar "Revisado" grava quem/quando e o histórico', function (string $quem) {
    $u = $this->{$quem};
    $s = rdsEmRevisao(rdsCriar(), $this->ana);

    expect(rdsRevisado($s, $u))->toBeTrue()->and(rdsRevisado($s, $u))->toBeFalse();
    expect($s->fresh())->revisado_por_id->toBe($u->id)->and($s->fresh()->revisado_em)->not->toBeNull();
    $h = fn () => Historico::query()->where('entidade', 'solicitacao')->where('entidade_id', $s->id)->where('acao', 'revisado')->latest('id')->first();
    expect($h())->usuario_id->toBe($u->id)->valor_novo->toBe(['revisado' => true]);

    expect(rdsRevisado($s, $u, false))->toBeTrue();
    expect($s->fresh())->revisado_em->toBeNull()->revisado_por_id->toBeNull();
    expect($h())->valor_novo->toBe(['revisado' => false])
        ->and(Solicitacoes::descrever('revisado', [], ['revisado' => false]))->toBe('Revisão interna: “Revisado” desmarcado');
})->with(['ana', 'gerente']);

it('visualizador não marca e fora da revisão é recusado', function () {
    $s = rdsCriar();
    expect(fn () => rdsRevisado($s, $this->ana))
        ->toThrow(SolicitacaoException::class, 'Só dá para marcar ou desmarcar “Revisado” com o status em revisão interna');

    $s = rdsEmRevisao($s, $this->ana);
    expect(fn () => rdsRevisado($s, $this->visualizador))->toThrow(AuthorizationException::class);
    expect($s->fresh()->revisado_em)->toBeNull();
});

it('concluir a partir da revisão sem "Revisado" é recusado — colaborador e gerente', function (string $quem) {
    $u = $this->{$quem};
    $s = rdsEmRevisao(rdsCriar(), $this->ana);

    expect(fn () => rdsConcluir($s, $u, ['semEtapaEntrega' => true]))
        ->toThrow(SolicitacaoException::class, 'Marque “Revisado” antes de concluir.');
    expect($s->fresh()->status)->toBe('revisao_interna');

    rdsRevisado($s, $u);
    expect(rdsConcluir($s, $u))->toBeTrue();
    expect($s->fresh())->status->toBe('concluida')->revisado_por_id->toBe($u->id);
})->with(['ana', 'gerente']);

it('concluir direto, sem revisão, continua permitido', function () {
    $s = rdsCriar();
    $ordem = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($s->id, $ordem, true, $this->ana);

    expect(rdsConcluir($s, $this->ana))->toBeTrue();
});

it('devolver e reentrar limpam o "Revisado"; desfazer conclusão também', function () {
    $s = rdsEmRevisao(rdsCriar(), $this->ana);
    rdsRevisado($s, $this->ana);

    rdsEditar($s, $this->ana, ['status' => 'em_andamento']);
    expect($s->fresh()->revisado_em)->toBeNull();
    expect(Historico::query()->where('entidade', 'solicitacao')->where('entidade_id', $s->id)->where('acao', 'status')->latest('id')->first())
        ->valor_anterior->toMatchArray(['status' => 'revisao_interna', 'revisado' => true, 'revisado_por_id' => $this->ana->id])
        ->valor_anterior->toHaveKey('revisado_em')
        ->valor_novo->toBe(['status' => 'em_andamento', 'revisado' => false]);

    rdsEditar($s, $this->ana, ['status' => 'revisao_interna']);
    expect($s->fresh()->revisado_em)->toBeNull();

    rdsRevisado($s, $this->ana);
    rdsConcluir($s, $this->ana);
    rdsEditar($s, $this->gerente, ['status' => 'revisao_interna', 'motivo' => 'Conferir de novo']);
    expect($s->fresh())->status->toBe('revisao_interna')->revisado_em->toBeNull();
});

it('tela: o check "Revisado" reflete o servidor sem recarregar e a lista mostra a marca', function () {
    $s = rdsEmRevisao(rdsCriar(), $this->ana);
    $this->travelTo('2026-11-23 16:20:00');

    $tela = Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->assertDontSeeHtml('class="marca-revisado"');
    $versaoAberta = $tela->get('versao');
    $tela->set('form.status', 'concluida')
        ->assertSee('Marque “Revisado” antes de concluir.')
        ->set('form.status', 'revisao_interna')
        ->set('form.observacoes', 'Ainda não salvo')
        ->call('marcarRevisado', true)
        ->assertSet('mensagem', 'Marcada como revisada.')
        ->assertSet('rodadaRevisado', 1)
        ->assertSet('form.observacoes', 'Ainda não salvo')
        ->assertSee('Revisado por Ana em 23/11/2026 16:20')
        ->assertSeeHtml('wire:key="revisado-'.$s->id.'-1-1"')
        ->assertSeeHtml('class="marca-revisado"');
    // Marcar "Revisado" não muda a versão (como as etapas).
    expect($tela->get('versao'))->toBe($versaoAberta)->toBe(AtualizarSolicitacao::versao($s->id));

    $tela->set('form.status', 'concluida')->set('form.entrega_confirmada', true)
        ->call('salvar')->assertSee('Alterações salvas.')
        ->assertSee('Revisão interna: revisado por Ana em 23/11/2026 16:20');
    expect($s->fresh())->status->toBe('concluida')->observacoes->toBe('Ainda não salvo');
});

it('tela: visualizador não marca', function () {
    $s = rdsEmRevisao(rdsCriar(), $this->ana);

    Livewire::actingAs($this->visualizador)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->call('marcarRevisado', true)->assertForbidden();
    expect($s->fresh()->revisado_em)->toBeNull();
});
