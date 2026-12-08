<?php

use App\Domain\Revisao\Auditoria;
use App\Domain\Solicitacoes\AlteracaoSolicitacao;
use App\Domain\Solicitacoes\AtualizarSolicitacao;
use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\DevolverAuditoriaSolicitacao;
use App\Domain\Solicitacoes\MarcarAuditadoSolicitacao;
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
| Auditoria nas solicitações (08/12/2026, regras §3 "Auditoria" e §5): empresa com auditor só conclui pela revisão
| com "Revisado" e "Auditado"; "Auditado" pela auditora da empresa ou gerência; devolução com motivo; trocar a empresa
| de uma solicitação em revisão recomeça a revisão.
*/

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->auditora = User::factory()->auditor()->create(['nome' => 'Fabiana']);
    $this->outraAuditora = User::factory()->auditor()->create(['nome' => 'Rita']);
    $this->fast = Empresa::factory()->create(['grupo' => 'FAST', 'analista_id' => $this->ana->id, 'auditor_id' => $this->auditora->id]);
    $this->livre = Empresa::factory()->create(['analista_id' => $this->ana->id]);
});

function audsCriar(Empresa $e): Solicitacao
{
    return app(CriarSolicitacao::class)->executar(new NovaSolicitacao(
        tipo: 'ferias', empresaId: $e->id, funcionarioNome: 'Fulano de Tal', canal: 'onvio', recebidaEm: '2026-11-19',
    ), test()->gerente, '2026-11-23');
}

function audsEditar(Solicitacao $s, User $u, array $dados = []): bool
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

function audsConcluir(Solicitacao $s, User $u, array $dados = []): bool
{
    return audsEditar($s, $u, $dados + ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]);
}

/** Entrega marcada, em revisão e com "Revisado" (pela Ana). */
function audsRevisada(Solicitacao $s): Solicitacao
{
    $ordem = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($s->id, $ordem, true, test()->ana);
    audsEditar($s, test()->ana, ['status' => 'revisao_interna']);
    app(MarcarRevisadoSolicitacao::class)->executar($s->id, true, test()->ana);

    return $s->fresh();
}

function audsAuditado(Solicitacao $s, User $u, bool $v = true): bool
{
    return app(MarcarAuditadoSolicitacao::class)->executar($s->id, $v, $u);
}

it('empresa com auditor: concluir exige revisão com "Revisado" e "Auditado", inclusive para a gerência', function () {
    $s = audsRevisada(audsCriar($this->fast));
    expect(fn () => audsConcluir($s, $this->gerente))->toThrow(SolicitacaoException::class, Auditoria::MSG_CONCLUIR);

    expect(audsAuditado($s, $this->auditora))->toBeTrue();
    expect(audsConcluir($s, $this->ana))->toBeTrue();
    expect($s->fresh())->status->toBe('concluida')->auditado_por_id->toBe($this->auditora->id);
});

it('empresa com auditor: concluir direto (sem revisão) é recusado; sem auditor, como antes', function () {
    $s = audsCriar($this->fast);
    $ordem = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($s->id, $ordem, true, $this->ana);
    expect(fn () => audsConcluir($s, $this->ana))->toThrow(SolicitacaoException::class, Auditoria::MSG_CONCLUIR);

    $livre = audsCriar($this->livre);
    $ordem = DB::table('solicitacao_etapas')->where('solicitacao_id', $livre->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($livre->id, $ordem, true, $this->ana);
    expect(audsConcluir($livre, $this->ana))->toBeTrue();
});

it('quem marca "Auditado": auditora da empresa e gerência; colaborador e outra auditora não', function () {
    $s = audsRevisada(audsCriar($this->fast));
    expect(fn () => audsAuditado($s, $this->ana))->toThrow(AuthorizationException::class);
    expect(fn () => audsAuditado($s, $this->outraAuditora))->toThrow(AuthorizationException::class);
    expect(audsAuditado($s, $this->gerente))->toBeTrue();
    expect(Historico::query()->where('entidade', 'solicitacao')->where('entidade_id', $s->id)->where('acao', 'auditado')->latest('id')->first())
        ->usuario_id->toBe($this->gerente->id);
});

it('devolução pela auditoria com motivo; colaborador não usa a devolução da auditoria', function () {
    $s = audsRevisada(audsCriar($this->fast));
    audsAuditado($s, $this->auditora);
    $devolver = fn (?string $m, User $u) => app(DevolverAuditoriaSolicitacao::class)->executar($s->id, AtualizarSolicitacao::versao($s->id), $m, $u);

    expect(fn () => $devolver('Falta recibo', $this->ana))->toThrow(AuthorizationException::class);
    expect(fn () => $devolver('', $this->auditora))->toThrow(SolicitacaoException::class, Auditoria::MSG_MOTIVO);

    $devolver('Falta recibo assinado', $this->auditora);
    expect($s->fresh())->status->toBe('em_andamento')->revisado_em->toBeNull()->auditado_em->toBeNull();
    $h = Historico::query()->where('entidade', 'solicitacao')->where('entidade_id', $s->id)->where('acao', 'status')->latest('id')->first();
    expect(Solicitacoes::descrever('status', $h->valor_anterior, $h->valor_novo))->toContain('devolvida pela auditoria — motivo: Falta recibo assinado');
});

it('trocar a empresa de uma solicitação em revisão limpa "Revisado" e "Auditado"', function () {
    $s = audsRevisada(audsCriar($this->fast));
    audsAuditado($s, $this->auditora);

    audsEditar($s, $this->gerente, ['empresaId' => $this->livre->id]);
    expect($s->fresh())->empresa_id->toBe($this->livre->id)->status->toBe('revisao_interna')
        ->revisado_em->toBeNull()->auditado_em->toBeNull();
});

it('tela: auditora vê a caixa "Auditado" e marca; lista mostra ✓✓', function () {
    $s = audsRevisada(audsCriar($this->fast));

    Livewire::actingAs($this->auditora)->test(Solicitacoes::class)
        ->call('abrir', $s->id)
        ->assertSeeHtml('wire:change="marcarAuditado($event.target.checked)"')
        ->call('marcarAuditado', true)
        ->assertSet('erro', null)
        ->assertSee('Auditado por Fabiana')
        ->call('fecharPainel')
        ->assertSeeHtml('Revisão interna — revisado e auditado');
});

it('trocar a empresa e concluir no mesmo salvar é recusado', function () {
    $outra = Empresa::factory()->create(['analista_id' => $this->ana->id, 'auditor_id' => $this->outraAuditora->id]);
    $s = audsRevisada(audsCriar($this->fast));
    audsAuditado($s, $this->auditora);

    expect(fn () => audsConcluir($s, $this->gerente, ['empresaId' => $outra->id]))
        ->toThrow(SolicitacaoException::class, 'Trocar a empresa recomeça a revisão e a auditoria');
    expect($s->fresh())->empresa_id->toBe($this->fast->id)->status->toBe('revisao_interna');
});

it('auditora não edita, não marca etapa nem "Revisado" e não cria solicitação', function () {
    $s = audsRevisada(audsCriar($this->fast));
    expect(fn () => audsEditar($s, $this->auditora, ['observacoes' => 'teste']))->toThrow(AuthorizationException::class);
    expect(fn () => app(MarcarRevisadoSolicitacao::class)->executar($s->id, false, $this->auditora))->toThrow(AuthorizationException::class);
    expect(fn () => app(MarcarEtapaSolicitacao::class)->executar($s->id, 1, false, $this->auditora))->toThrow(AuthorizationException::class);
    expect(fn () => app(CriarSolicitacao::class)->executar(new NovaSolicitacao(
        tipo: 'ferias', empresaId: $this->fast->id, funcionarioNome: 'Beltrano', canal: 'onvio', recebidaEm: '2026-11-19',
    ), $this->auditora, '2026-11-23'))->toThrow(AuthorizationException::class);
});

it('motivo de devolução passa pelo filtro LGPD', function () {
    $s = audsRevisada(audsCriar($this->fast));
    expect(fn () => app(DevolverAuditoriaSolicitacao::class)->executar($s->id, AtualizarSolicitacao::versao($s->id), 'login: maria / senha 123', $this->auditora))
        ->toThrow(SolicitacaoException::class);
});
