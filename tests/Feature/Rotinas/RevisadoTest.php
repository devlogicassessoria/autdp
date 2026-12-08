<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Rotinas\AlteracaoEmMassa;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AplicarEmMassa;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\MarcarRevisado;
use App\Domain\Rotinas\RotinaException;
use App\Livewire\Rotinas;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Check "Revisado" e revisão antes do envio na folha (decisão de 02/12/2026, regras §3):
| - "Revisado" só em revisão interna (gravada), por quem pode editar; marcar/desmarcar vão para o histórico;
| - concluir a partir da revisão exige "Revisado" (inclusive gerente); entrar de novo/devolver limpa; concluir mantém;
| - folha: entrar em revisão não exige a entrega e é recusado com ela marcada; marcar a entrega em revisão exige "Revisado".
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->visualizador = User::factory()->visualizador()->create(['nome' => 'Vera']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '102', 'razao_social' => 'BETA SERVICOS LTDA', 'analista_id' => $this->ana->id]);
    $this->domestica = Empresa::factory()->tipo('domestica')->create(['codigo' => '103', 'razao_social' => 'CASA DOMESTICA', 'analista_id' => $this->ana->id]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function rdoAtividade(Empresa $e, string $servico = 'fgts'): Registro
{
    return Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $servico)->sole();
}

function rdoSalvar(Registro $r, User $u, array $dados = []): bool
{
    $r->refresh();

    return app(AtualizarRegistro::class)->executar($r->id, $u, new AlteracaoRegistro(...$dados + [
        'versao' => AtualizarRegistro::versao($r->id),
        'status' => $r->status,
        'pendencias' => $r->pendencias,
        'observacoes' => $r->observacoes,
        'responsavelId' => $r->responsavel_id,
    ]), '2026-11-23');
}

function rdoConcluir(Registro $r, User $u, array $dados = []): bool
{
    return rdoSalvar($r, $u, $dados + ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]);
}

function rdoEtapaEntrega(Registro $r): int
{
    return (int) DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.indica_entrega', true)->value('re.etapa_id');
}

function rdoEntrega(Registro $r, User $u, bool $marcar = true): bool
{
    return app(MarcarEtapa::class)->executar($r->id, rdoEtapaEntrega($r), $marcar, $u);
}

function rdoRevisado(Registro $r, User $u, bool $revisado = true): bool
{
    return app(MarcarRevisado::class)->executar($r->id, $revisado, $u);
}

/** Atividade em revisão interna: FGTS com a entrega marcada; folha sem a entrega. */
function rdoEmRevisao(Registro $r, User $u): Registro
{
    if ($r->servico_codigo !== 'folha') {
        rdoEntrega($r, $u);
    }
    rdoSalvar($r, $u, ['status' => 'revisao_interna']);

    return $r->fresh();
}

function rdoHistorico(Registro $r, string $acao): ?Historico
{
    return Historico::query()->where('entidade', 'registro')->where('entidade_id', $r->id)->where('acao', $acao)->latest('id')->first();
}

it('migration aplicada: colunas, FK e CHECKs de revisado', function () {
    expect(DB::table('migrations')->where('migration', '2026_12_02_110000_add_revisado_to_dp_registros_e_solicitacoes')->exists())->toBeTrue();
    $r = rdoAtividade($this->alfa);

    // Só um dos dois campos: recusado.
    expect(fn () => DB::transaction(fn () => DB::table('registros')->where('id', $r->id)->update(['revisado_em' => now()])))
        ->toThrow(QueryException::class, 'registros_revisado_completo');
    // Revisado fora de revisão/concluída: recusado.
    expect(fn () => DB::transaction(fn () => DB::table('registros')->where('id', $r->id)->update(['revisado_em' => now(), 'revisado_por_id' => $this->ana->id])))
        ->toThrow(QueryException::class, 'registros_revisado_so_revisao_ou_concluida');
});

it('marcar e desmarcar "Revisado" grava quem/quando e o histórico', function (string $quem) {
    $u = $this->{$quem};
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    expect($r->revisado_em)->toBeNull();

    $this->travelTo('2026-11-23 14:35:00');
    expect(rdoRevisado($r, $u))->toBeTrue();
    expect($r->fresh())->revisado_por_id->toBe($u->id)
        ->and($r->fresh()->revisado_em->timezone('America/Sao_Paulo')->format('Y-m-d H:i'))->toBe('2026-11-23 14:35');
    expect(rdoHistorico($r, 'revisado'))
        ->usuario_id->toBe($u->id)
        ->valor_anterior->toBe(['revisado' => false])
        ->valor_novo->toBe(['revisado' => true]);

    // Valor desejado, não "inverter": repetir não muda nada.
    expect(rdoRevisado($r, $u))->toBeFalse()
        ->and(Historico::query()->where('entidade_id', $r->id)->where('acao', 'revisado')->count())->toBe(1);

    expect(rdoRevisado($r, $u, false))->toBeTrue();
    expect($r->fresh())->revisado_em->toBeNull()->revisado_por_id->toBeNull();
    expect(rdoHistorico($r, 'revisado'))
        ->valor_anterior->toMatchArray(['revisado' => true, 'revisado_por_id' => $u->id])
        ->valor_novo->toBe(['revisado' => false]);
    expect(Rotinas::descrever('revisado', [], ['revisado' => true]))->toBe('Revisão interna: marcada como revisada');
})->with(['ana', 'gerente']);

it('quem fez também pode revisar (sem restrição de outra pessoa)', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    expect(rdoRevisado($r, $this->ana))->toBeTrue();
});

it('visualizador não marca "Revisado"', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);

    expect(fn () => rdoRevisado($r, $this->visualizador))->toThrow(AuthorizationException::class);
    expect($r->fresh()->revisado_em)->toBeNull();
    Livewire::actingAs($this->visualizador)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->assertSeeHtml('wire:change="marcarRevisado($event.target.checked)"')
        ->call('marcarRevisado', true)->assertForbidden();
    expect($r->fresh()->revisado_em)->toBeNull();
});

it('competência fechada: "Revisado" é recusado', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    app(FecharCompetencia::class)->executar(Competencia::sole(), $this->gerente, confirmarNaoConcluidas: true);

    expect(fn () => rdoRevisado($r, $this->ana))->toThrow(AuthorizationException::class)
        ->and(fn () => rdoRevisado($r, $this->gerente))->toThrow(AuthorizationException::class);
    expect($r->fresh()->revisado_em)->toBeNull();
});

it('marcar "Revisado" não muda a versão da atividade (não invalida formulário aberto)', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    $versao = AtualizarRegistro::versao($r->id);

    rdoRevisado($r, $this->gerente);
    expect(AtualizarRegistro::versao($r->id))->toBe($versao);
    // Quem abriu antes conclui com a versão antiga: a conclusão confere o "Revisado" gravado.
    expect(app(AtualizarRegistro::class)->executar($r->id, $this->ana, new AlteracaoRegistro(
        versao: $versao, status: 'concluida', responsavelId: $r->responsavel_id,
        dataConclusao: '2026-11-23', entregaConfirmada: true,
    ), '2026-11-23'))->toBeTrue();
});

it('colaborador fora da carteira não marca "Revisado"', function () {
    $outro = User::factory()->create(['nome' => 'Bruno']);
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);

    expect(fn () => rdoRevisado($r, $outro))->toThrow(AuthorizationException::class);
});

it('marcar "Revisado" fora da revisão interna é recusado', function (string $status) {
    $r = rdoAtividade($this->alfa);
    DB::table('registros')->where('id', $r->id)->update(['status' => $status]);

    expect(fn () => rdoRevisado($r, $this->gerente))
        ->toThrow(RotinaException::class, 'Só dá para marcar ou desmarcar “Revisado” com o status em revisão interna');
    expect($r->fresh()->revisado_em)->toBeNull();
})->with(['pendente', 'em_andamento', 'suspensa']);

it('concluir a partir da revisão sem "Revisado" é recusado — colaborador e gerente', function (string $quem) {
    $u = $this->{$quem};
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);

    expect(fn () => rdoConcluir($r, $u, ['semEtapaEntrega' => true]))
        ->toThrow(RotinaException::class, 'Marque “Revisado” antes de concluir.');
    expect($r->fresh()->status)->toBe('revisao_interna');

    rdoRevisado($r, $u);
    expect(rdoConcluir($r, $u))->toBeTrue();
    // Concluída mantém quem revisou.
    expect($r->fresh())->status->toBe('concluida')->revisado_por_id->toBe($u->id)
        ->and($r->fresh()->revisado_em)->not->toBeNull();
})->with(['ana', 'gerente']);

it('concluir direto, sem passar pela revisão, continua permitido', function () {
    $r = rdoAtividade($this->alfa);
    rdoEntrega($r, $this->ana);
    rdoSalvar($r, $this->ana, ['status' => 'em_andamento']);

    expect(rdoConcluir($r, $this->ana))->toBeTrue();
    expect($r->fresh())->status->toBe('concluida')->revisado_em->toBeNull();
});

it('entrar de novo em revisão e devolver limpam o "Revisado" (com histórico); desfazer conclusão também', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    rdoRevisado($r, $this->gerente);

    // Devolver (outro status não final): limpa.
    rdoSalvar($r, $this->ana, ['status' => 'em_andamento']);
    expect($r->fresh())->revisado_em->toBeNull()->revisado_por_id->toBeNull();
    expect(rdoHistorico($r, 'status'))
        ->valor_anterior->toMatchArray(['status' => 'revisao_interna', 'revisado' => true, 'revisado_por_id' => $this->gerente->id])
        ->valor_anterior->toHaveKey('revisado_em')
        ->valor_novo->toMatchArray(['status' => 'em_andamento', 'revisado' => false]);
    expect(Rotinas::descrever('status', ['status' => 'revisao_interna'], ['status' => 'em_andamento', 'revisado' => false]))
        ->toBe('Status: Revisão interna → Em andamento — “Revisado” desmarcado');

    // Reentrar: revisão nova, começa sem "Revisado".
    rdoSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    expect($r->fresh()->revisado_em)->toBeNull();

    // Concluir com revisado; gerente desfaz a conclusão → limpa.
    rdoRevisado($r, $this->gerente);
    rdoConcluir($r, $this->ana);
    rdoSalvar($r, $this->gerente, ['status' => 'revisao_interna', 'motivo' => 'Conferir de novo']);
    expect($r->fresh())->status->toBe('revisao_interna')->revisado_em->toBeNull();
});

it('suspender a partir da revisão também limpa o "Revisado"', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    rdoRevisado($r, $this->ana);

    rdoSalvar($r, $this->ana, ['status' => 'suspensa', 'motivo' => 'Cliente pediu para aguardar']);
    expect($r->fresh())->status->toBe('suspensa')->revisado_em->toBeNull();
});

it('folha entra em revisão sem a etapa de entrega — colaborador e gerente', function (string $quem) {
    $r = rdoAtividade($this->alfa, 'folha');

    expect(rdoSalvar($r, $this->{$quem}, ['status' => 'revisao_interna']))->toBeTrue();
    expect($r->fresh()->status)->toBe('revisao_interna');
})->with(['ana', 'gerente']);

it('folha com a entrega marcada não entra em revisão (variável e doméstica)', function (string $tipo) {
    $r = rdoAtividade($this->{$tipo}, 'folha');
    rdoEntrega($r, $this->ana);
    $etapa = DB::table('servico_etapas')->where('id', rdoEtapaEntrega($r))->value('descricao');

    expect(fn () => rdoSalvar($r, $this->gerente, ['status' => 'revisao_interna']))
        ->toThrow(RotinaException::class, "Na folha, a revisão interna é feita antes do envio ao cliente. Desmarque “{$etapa}” ou conclua direto.");
    expect($r->fresh()->status)->toBe('pendente');
})->with(['alfa', 'domestica']);

it('folha em revisão: marcar a entrega exige "Revisado"; com ele, marca e conclui', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa, 'folha'), $this->ana);

    expect(fn () => rdoEntrega($r, $this->gerente))
        ->toThrow(RotinaException::class, 'Marque “Revisado” antes de “Enviada ao cliente”.');
    expect(DB::table('registro_etapas')->where('registro_id', $r->id)->where('etapa_id', rdoEtapaEntrega($r))->value('concluida'))->toBeFalse();

    // As outras etapas continuam livres.
    $outra = (int) DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.indica_entrega', false)->orderBy('se.ordem')->value('re.etapa_id');
    expect(app(MarcarEtapa::class)->executar($r->id, $outra, true, $this->ana))->toBeTrue();

    rdoRevisado($r, $this->ana);
    expect(rdoEntrega($r, $this->ana))->toBeTrue();
    expect(rdoConcluir($r, $this->ana))->toBeTrue();
    expect($r->fresh())->status->toBe('concluida')->revisado_por_id->toBe($this->ana->id);
});

it('folha em revisão sem "Revisado" e sem a entrega: colaborador não conclui (regra normal da etapa de entrega)', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa, 'folha'), $this->ana);
    rdoRevisado($r, $this->ana);

    expect(fn () => rdoConcluir($r, $this->ana))
        ->toThrow(RotinaException::class, 'Marque a etapa “Enviada ao cliente” antes de concluir. Só a gerência conclui sem ela.');
});

it('demais serviços continuam exigindo a etapa de entrega para entrar em revisão', function (string $servico) {
    $r = rdoAtividade($this->alfa, $servico);

    expect(fn () => rdoSalvar($r, $this->gerente, ['status' => 'revisao_interna']))
        ->toThrow(RotinaException::class, 'antes de pôr em revisão interna.');
    rdoEntrega($r, $this->ana);
    expect(rdoSalvar($r, $this->gerente, ['status' => 'revisao_interna']))->toBeTrue();
    // Fora da folha, desmarcar e marcar de novo a entrega em revisão continua livre.
    expect(rdoEntrega($r, $this->ana, false))->toBeTrue()->and(rdoEntrega($r, $this->ana))->toBeTrue();
})->with(['fgts', 'inss', 'dctf', 'd13a']);

it('alteração em massa aplica as regras de "Revisado" e da folha por atividade', function (string $quem) {
    $u = $this->{$quem};
    $lote = fn (string $servico, array $regs, array $dados) => new AlteracaoEmMassa(...$dados + [
        'competenciaId' => $this->competencia->id, 'servico' => $servico,
        'versoes' => collect($regs)->mapWithKeys(fn ($r) => [$r->id => AtualizarRegistro::versao($r->id)])->all(),
    ]);
    $massa = fn (AlteracaoEmMassa $a) => app(AplicarEmMassa::class)->executar($u, $a, '2026-11-23');

    // Folha entrando em revisão: a que já tem a entrega marcada é recusada.
    $folhaA = rdoAtividade($this->alfa, 'folha');
    $folhaB = rdoAtividade($this->beta, 'folha');
    rdoEntrega($folhaB, $this->ana);
    $res = $massa($lote('folha', [$folhaA, $folhaB], ['status' => 'revisao_interna']));
    expect(array_column($res->aplicadas, 'id'))->toBe([$folhaA->id])
        ->and($res->recusadas[0]['id'])->toBe($folhaB->id)
        ->and($res->recusadas[0]['motivo'])->toBe('Na folha, a revisão interna é feita antes do envio ao cliente. Desmarque “Enviada ao cliente” ou conclua direto.')
        ->and($folhaB->fresh()->status)->toBe('pendente');

    // Marcar a entrega no mesmo lote que põe em revisão: recusada (etapas primeiro, depois o status).
    rdoEntrega($folhaB, $this->ana, false);
    $res = $massa($lote('folha', [$folhaB], ['status' => 'revisao_interna', 'etapas' => [rdoEtapaEntrega($folhaB) => true]]));
    expect($res->aplicadas)->toBe([])->and($res->recusadas[0]['motivo'])->toContain('Na folha, a revisão interna é feita antes do envio');
    expect(DB::table('registro_etapas')->where('registro_id', $folhaB->id)->where('etapa_id', rdoEtapaEntrega($folhaB))->value('concluida'))->toBeFalse();

    // Folha em revisão sem "Revisado": marcar a entrega é recusado; com "Revisado", aplica.
    $res = $massa($lote('folha', [$folhaA], ['etapas' => [rdoEtapaEntrega($folhaA) => true]]));
    expect($res->recusadas[0]['motivo'])->toBe('Marque “Revisado” antes de “Enviada ao cliente”.');
    rdoRevisado($folhaA, $this->ana);
    $res = $massa($lote('folha', [$folhaA], ['etapas' => [rdoEtapaEntrega($folhaA) => true]]));
    expect(array_column($res->aplicadas, 'id'))->toBe([$folhaA->id]);

    // Concluir em massa: a que está em revisão sem "Revisado" é recusada; a revisada conclui.
    $fgtsA = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    $fgtsB = rdoEmRevisao(rdoAtividade($this->beta), $this->ana);
    rdoRevisado($fgtsA, $this->ana);
    $res = $massa($lote('fgts', [$fgtsA, $fgtsB], ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]));
    expect(array_column($res->aplicadas, 'id'))->toBe([$fgtsA->id])
        ->and($res->recusadas[0]['id'])->toBe($fgtsB->id)
        ->and($res->recusadas[0]['motivo'])->toBe('Marque “Revisado” antes de concluir.')
        ->and($fgtsA->fresh()->status)->toBe('concluida')
        ->and($fgtsB->fresh()->status)->toBe('revisao_interna');
})->with(['ana', 'gerente']);

it('massa: a confirmação de "concluída" lista as atividades em revisão sem "Revisado"', function () {
    $semRev = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    $revisada = rdoEmRevisao(rdoAtividade($this->beta), $this->ana);
    rdoRevisado($revisada, $this->ana);

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('iniciarMassa')->set('massaServico', 'fgts')
        ->set('massaSelecionadas', [(string) $semRev->id, (string) $revisada->id])
        ->set('massaStatus', 'concluida')->set('massaDataConclusao', '2026-11-23')->set('massaEntregaConfirmada', true)
        ->call('revisarMassa')
        ->assertSet('massaPasso', 'confirmacao')
        ->assertSet('massaConfirmacao.semRevisado', [['id' => $semRev->id, 'codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA']])
        ->assertSee('1 atividade(s) em revisão interna sem “Revisado” marcado serão recusadas')
        ->call('aplicarMassa')
        ->assertSet('massaResultado.recusadas', fn ($r) => array_column($r, 'id') === [$semRev->id]);
    expect($revisada->fresh()->status)->toBe('concluida');
});

it('tela: o check "Revisado" reflete o servidor sem recarregar e o quadro mostra a marca', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    $this->travelTo('2026-11-23 14:35:00');

    $tela = Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->assertSee('Revisado')
        ->assertDontSeeHtml('class="marca-revisado"');
    expect(rdoCaixaRevisado($tela->html()))->toBe(['chave' => "revisado-{$r->id}-0-0", 'marcada' => false]);
    $versao = $tela->get('versao');

    $tela->set('observacoes', 'Texto ainda não salvo')
        ->call('marcarRevisado', true)
        ->assertSet('erro', null)
        ->assertSet('mensagem', 'Marcada como revisada.')
        ->assertSet('rodadaRevisado', 1)
        ->assertSet('observacoes', 'Texto ainda não salvo')
        ->assertSee('Revisado por Ana em 23/11/2026 14:35')
        ->assertSeeHtml('class="marca-revisado"')
        ->assertSeeHtml('aria-label="Revisão interna — revisado"');
    expect(rdoCaixaRevisado($tela->html()))->toBe(['chave' => "revisado-{$r->id}-1-1", 'marcada' => true])
        // Marcar "Revisado" não muda a versão (como as etapas): o formulário aberto continua válido.
        ->and($tela->get('versao'))->toBe($versao)->toBe(AtualizarRegistro::versao($r->id));

    // Salvar não acusa conflito; concluir agora passa (revisado_em relido sob a trava).
    $tela->set('status', 'concluida')->set('entregaConfirmada', true)
        ->call('salvar')->assertSee('Alterações salvas.');
    expect($r->fresh()->status)->toBe('concluida');
    $tela->assertSee('Revisão interna: revisado por Ana em 23/11/2026 14:35')
        ->assertDontSeeHtml('wire:change="marcarRevisado');
});

it('tela: desmarcar, recusa e aviso de conclusão sem "Revisado"', function () {
    $r = rdoEmRevisao(rdoAtividade($this->alfa), $this->ana);
    rdoRevisado($r, $this->ana);

    $tela = Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->call('marcarRevisado', false)
        ->assertSet('mensagem', '“Revisado” desmarcado.')
        ->assertDontSee('Revisado por');
    expect(rdoCaixaRevisado($tela->html())['marcada'])->toBeFalse();

    $tela->set('status', 'concluida')
        ->assertSee('Marque “Revisado” antes de concluir.')
        ->set('entregaConfirmada', true)
        ->call('salvar')
        ->assertSet('erro', 'Marque “Revisado” antes de concluir.');

    // Status gravado fora da revisão (mudou por outra pessoa): a recusa troca a caixa pela do servidor.
    DB::table('registros')->where('id', $r->id)->update(['status' => 'em_andamento']);
    $tela->call('marcarRevisado', true)
        ->assertSet('rodadaRevisado', 2)
        ->assertSet('erro', 'Só dá para marcar ou desmarcar “Revisado” com o status em revisão interna (salve o status antes).');
    expect($r->fresh()->revisado_em)->toBeNull();
});

it('tela da folha: avisos de revisão antes do envio', function () {
    $r = rdoAtividade($this->alfa, 'folha');
    rdoEntrega($r, $this->ana);

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->set('status', 'revisao_interna')
        ->assertSee('Na folha, a revisão interna é feita antes do envio ao cliente. Desmarque “Enviada ao cliente” ou conclua direto.')
        ->assertDontSee('antes de pôr em revisão interna');

    rdoEntrega($r, $this->ana, false);
    rdoSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    $tela = Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        // Sem legenda fixa (08/12/2026): a orientação vem como recusa, ao tentar marcar a entrega.
        ->assertDontSee('Na folha, marque “Revisado” antes de')
        ->call('marcarEtapa', rdoEtapaEntrega($r), true)
        ->assertSet('erro', 'Marque “Revisado” antes de “Enviada ao cliente”.');
    expect(caixaDeEtapa($tela->html(), 'marcarEtapa('.rdoEtapaEntrega($r).',')['marcada'])->toBeFalse();

    $tela->call('marcarRevisado', true)
        ->call('marcarEtapa', rdoEtapaEntrega($r), true)
        ->assertSet('erro', null);
    expect(caixaDeEtapa($tela->html(), 'marcarEtapa('.rdoEtapaEntrega($r).',')['marcada'])->toBeTrue();

    // Sem legendas fixas na caixa "Revisado" (instruções no "?" da tela).
    $tela->call('marcarRevisado', false)
        ->assertDontSee('Na folha, marque “Revisado” antes de')
        ->assertDontSee('Para concluir a partir da revisão, “Revisado” precisa estar marcado.');
});

/**
 * Caixa "Revisado" no HTML renderizado: chave do wire:key e se sai marcada.
 *
 * @return array{chave: string, marcada: bool}|null
 */
function rdoCaixaRevisado(string $html): ?array
{
    if (! preg_match('/wire:key="(revisado-[^"]+)"[^>]*>\s*<label class="opcao">\s*<input type="checkbox"([^>]*)wire:change="marcarRevisado/s', $html, $m)) {
        return null;
    }

    return ['chave' => $m[1], 'marcada' => (bool) preg_match('/\schecked(?:="checked")?\s/', $m[2].' ')];
}
