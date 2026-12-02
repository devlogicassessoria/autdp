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
use App\Models\Solicitacao;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Revisão interna nas solicitações (30/11/2026): exige a etapa de entrega marcada e a documentação completa.
*/

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->empresa = Empresa::factory()->create(['analista_id' => $this->ana->id]);
});

function rsCriar(array $dados = []): Solicitacao
{
    return app(CriarSolicitacao::class)->executar(new NovaSolicitacao(...$dados + [
        'tipo' => 'ferias', 'empresaId' => test()->empresa->id, 'funcionarioNome' => 'Fulano de Tal',
        'canal' => 'onvio', 'recebidaEm' => '2026-11-19',
    ]), test()->gerente, '2026-11-23');
}

function rsEditar(Solicitacao $s, User $u, array $dados = [], string $hoje = '2026-11-23'): bool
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
    ]), $hoje);
}

function rsMarcarEntrega(Solicitacao $s, User $u): void
{
    $ordem = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($s->id, $ordem, true, $u);
}

it('revisão exige a etapa de entrega marcada — colaborador e gerente', function (string $quem) {
    $u = $this->{$quem};
    $s = rsCriar();

    expect(fn () => rsEditar($s, $u, ['status' => 'revisao_interna', 'semEtapaEntrega' => true]))
        ->toThrow(SolicitacaoException::class, 'Marque a etapa “Enviado ao cliente” antes de pôr em revisão interna.');
    expect($s->fresh()->status)->toBe('pendente');

    rsMarcarEntrega($s, $u);
    expect(rsEditar($s, $u, ['status' => 'revisao_interna']))->toBeTrue();
    expect($s->fresh()->status)->toBe('revisao_interna');
})->with(['ana', 'gerente']);

it('revisão com documentação incompleta é recusada', function () {
    $s = rsCriar(['documentacaoCompleta' => false, 'documentacaoPendente' => 'Aviso de férias assinado']);
    rsMarcarEntrega($s, $this->ana);

    expect(fn () => rsEditar($s, $this->ana, ['status' => 'revisao_interna']))
        ->toThrow(SolicitacaoException::class, 'Informe quando a documentação ficou completa antes de pôr em revisão interna.');

    // Informando a data em que ficou completa, entra.
    rsEditar($s, $this->ana, ['status' => 'revisao_interna', 'documentacaoCompletaEm' => '2026-11-20']);
    expect($s->fresh())->status->toBe('revisao_interna')->prazo->format('Y-m-d')->toBe('2026-11-23');
});

it('concluir a partir da revisão: data sugerida = data da etapa de entrega; regras de conclusão valem', function () {
    $s = rsCriar();
    $this->travelTo('2026-11-24 16:00:00');
    rsMarcarEntrega($s, $this->ana);
    rsEditar($s, $this->ana, ['status' => 'revisao_interna'], '2026-11-24');
    app(MarcarRevisadoSolicitacao::class)->executar($s->id, true, $this->gerente);  // exige "Revisado" (02/12/2026)
    $this->travelTo('2026-11-26 09:00:00');

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->assertSet('form.data_conclusao', '2026-11-24')
        ->set('form.status', 'concluida')
        ->call('salvar')
        ->assertSee('confirme que os documentos foram entregues')
        ->set('form.entrega_confirmada', true)
        ->call('salvar')
        ->assertSee('Alterações salvas.');

    expect($s->fresh())->status->toBe('concluida')->concluida_em->format('Y-m-d')->toBe('2026-11-24');
});

it('data sugerida nunca antes da documentação completa (nem do recebimento)', function () {
    $s = rsCriar(['documentacaoCompleta' => false, 'documentacaoPendente' => 'Aviso de férias assinado']);
    rsMarcarEntrega($s, $this->ana);                                            // etapa em 23/11
    $this->travelTo('2026-11-26 09:00:00');
    rsEditar($s, $this->ana, ['status' => 'revisao_interna', 'documentacaoCompletaEm' => '2026-11-25'], '2026-11-26');
    app(MarcarRevisadoSolicitacao::class)->executar($s->id, true, $this->ana);  // exige "Revisado" (02/12/2026)

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->assertSet('form.data_conclusao', '2026-11-25')
        ->set('form.status', 'concluida')->set('form.entrega_confirmada', true)
        ->call('salvar')->assertSee('Alterações salvas.');
    expect($s->fresh()->concluida_em->format('Y-m-d'))->toBe('2026-11-25');

    // Pelo recebimento: etapa marcada (fora da aplicação) antes de receber.
    $outra = rsCriar(['recebidaEm' => '2026-11-23']);
    rsMarcarEntrega($outra, $this->ana);
    rsEditar($outra, $this->ana, ['status' => 'revisao_interna'], '2026-11-26');
    DB::table('solicitacao_etapas')->where('solicitacao_id', $outra->id)->where('indica_entrega', true)
        ->update(['concluida_em' => '2026-11-20 10:00:00-03']);
    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->call('abrir', $outra->id)->assertSet('form.data_conclusao', '2026-11-23');
});

it('revisão vencida conta como em atraso e aparece no total de revisão', function () {
    $s = rsCriar();                       // prazo 23/11
    rsMarcarEntrega($s, $this->ana);
    rsEditar($s, $this->ana, ['status' => 'revisao_interna']);
    $this->travelTo('2026-11-24 09:00:00');

    Livewire::actingAs($this->ana)->test(Solicitacoes::class)
        ->assertViewHas('totais', fn ($t) => $t['em_atraso'] === 1 && $t['revisao_interna'] === 1 && $t['abertas'] === 1)
        ->assertSee('Revisão interna');
});
