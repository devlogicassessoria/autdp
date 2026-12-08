<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Revisao\Auditoria;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\DevolverAuditoria;
use App\Domain\Rotinas\Indicadores;
use App\Domain\Rotinas\MarcarAuditado;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Auditoria (decisão de 08/12/2026, regras §3 "Auditoria"):
| - empresa com auditor: concluir só a partir da revisão com "Revisado" e "Auditado", para todos (inclusive gerência);
| - "Auditado": auditor da empresa ou gerência; só em revisão com "Revisado"; desmarcar "Revisado" desmarca "Auditado";
| - devolver pela auditoria: revisão → em andamento, com motivo, limpando as duas caixas;
| - folha de empresa com auditor: a entrega só com revisão, "Revisado" e "Auditado";
| - auditor vê as atividades das empresas de que é auditor e não edita; empresa sem auditor segue como antes.
| Grupo e segmento não entram na regra: só o auditor da empresa.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->visualizador = User::factory()->visualizador()->create(['nome' => 'Vera']);
    $this->auditoraFast = User::factory()->auditor()->create(['nome' => 'Fabiana']);
    $this->auditoraRural = User::factory()->auditor()->create(['nome' => 'Rita']);
    // Grupo e segmento independentes; o auditor é escolhido por empresa.
    $this->fast = Empresa::factory()->create(['codigo' => '201', 'razao_social' => 'FAST COMERCIO LTDA', 'grupo' => 'FAST',
        'analista_id' => $this->ana->id, 'auditor_id' => $this->auditoraFast->id]);
    $this->rural = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'FAZENDA BOA VISTA', 'grupo' => 'FAST',
        'segmento' => 'Produtor rural', 'analista_id' => $this->ana->id, 'auditor_id' => $this->auditoraRural->id]);
    $this->livre = Empresa::factory()->create(['codigo' => '203', 'razao_social' => 'LIVRE SERVICOS LTDA', 'analista_id' => $this->ana->id]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function audAtividade(Empresa $e, string $servico = 'fgts'): Registro
{
    return Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $servico)->sole();
}

function audSalvar(Registro $r, User $u, array $dados = []): bool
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

function audConcluir(Registro $r, User $u, array $dados = []): bool
{
    return audSalvar($r, $u, $dados + ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]);
}

function audEntrega(Registro $r, User $u, bool $marcar = true): bool
{
    $etapa = (int) DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.indica_entrega', true)->value('re.etapa_id');

    return app(MarcarEtapa::class)->executar($r->id, $etapa, $marcar, $u);
}

function audRevisado(Registro $r, User $u, bool $v = true): bool
{
    return app(MarcarRevisado::class)->executar($r->id, $v, $u);
}

function audAuditado(Registro $r, User $u, bool $v = true): bool
{
    return app(MarcarAuditado::class)->executar($r->id, $v, $u);
}

/** FGTS: entrega marcada, em revisão e com "Revisado" (pela Ana). */
function audRevisada(Registro $r): Registro
{
    audEntrega($r, test()->ana);
    audSalvar($r, test()->ana, ['status' => 'revisao_interna']);
    audRevisado($r, test()->ana);

    return $r->fresh();
}

function audHistorico(Registro $r, string $acao): ?Historico
{
    return Historico::query()->where('entidade', 'registro')->where('entidade_id', $r->id)->where('acao', $acao)->latest('id')->first();
}

it('migrations aplicadas: cargo, colunas e CHECKs do "Auditado"', function () {
    expect(DB::table('migrations')->where('migration', '2026_12_08_100100_add_auditoria_e_segmento_to_dp')->exists())->toBeTrue()
        ->and($this->auditoraFast->fresh()->papel)->toBe(User::PAPEL_AUDITOR);
    $r = audRevisada(audAtividade($this->fast));
    DB::table('registros')->where('id', $r->id)->update(['revisado_em' => null, 'revisado_por_id' => null]);

    expect(fn () => DB::transaction(fn () => DB::table('registros')->where('id', $r->id)->update(['auditado_em' => now()])))
        ->toThrow(QueryException::class, 'registros_auditado_completo');
    expect(fn () => DB::transaction(fn () => DB::table('registros')->where('id', $r->id)
        ->update(['auditado_em' => now(), 'auditado_por_id' => $this->auditoraFast->id])))
        ->toThrow(QueryException::class, 'registros_auditado_exige_revisado');
});

it('fluxo completo: revisado pela base, auditado pela auditora e concluído; a conclusão guarda quem auditou', function () {
    $r = audRevisada(audAtividade($this->fast));

    expect(audAuditado($r, $this->auditoraFast))->toBeTrue()->and(audAuditado($r, $this->auditoraFast))->toBeFalse();
    expect(audHistorico($r, 'auditado'))->usuario_id->toBe($this->auditoraFast->id)->valor_novo->toBe(['auditado' => true]);

    expect(audConcluir($r, $this->ana))->toBeTrue();
    expect($r->fresh())->status->toBe('concluida')
        ->auditado_por_id->toBe($this->auditoraFast->id)
        ->revisado_por_id->toBe($this->ana->id);
});

it('empresa com auditor: concluir sem a auditoria é recusado para todos, inclusive a gerência', function (string $quem) {
    $u = $this->{$quem};
    $r = audAtividade($this->fast);
    audEntrega($r, $this->ana);

    // Direto de "pendente" (sem passar pela revisão), mesmo com a entrega marcada.
    expect(fn () => audConcluir($r, $u))->toThrow(RotinaException::class, Auditoria::MSG_CONCLUIR);

    // Em revisão com "Revisado" e sem "Auditado".
    audSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    audRevisado($r, $this->ana);
    expect(fn () => audConcluir($r, $u))->toThrow(RotinaException::class, Auditoria::MSG_CONCLUIR);
    expect($r->fresh()->status)->toBe('revisao_interna');
})->with(['ana', 'gerente']);

it('a segunda confirmação da gerência (sem etapa de entrega) não dispensa a auditoria', function () {
    $r = audAtividade($this->fast);
    expect(fn () => audConcluir($r, $this->gerente, ['semEtapaEntrega' => true]))
        ->toThrow(RotinaException::class, Auditoria::MSG_CONCLUIR);
});

it('empresa sem auditor segue como antes: conclui direto', function () {
    $r = audAtividade($this->livre);
    audEntrega($r, $this->ana);
    expect(audConcluir($r, $this->ana))->toBeTrue();
});

it('suspender não exige auditoria', function () {
    $r = audAtividade($this->fast);
    expect(audSalvar($r, $this->ana, ['status' => 'suspensa', 'motivo' => 'Cliente pediu para suspender']))->toBeTrue();
});

it('quem marca "Auditado": a auditora da empresa e a gerência; colaborador, outra auditora e visualizador não', function () {
    $r = audRevisada(audAtividade($this->fast));

    foreach ([$this->ana, $this->auditoraRural, $this->visualizador] as $u) {
        expect(fn () => audAuditado($r, $u))->toThrow(AuthorizationException::class);
    }
    expect($r->fresh()->auditado_em)->toBeNull();

    expect(audAuditado($r, $this->gerente))->toBeTrue();
    expect($r->fresh()->auditado_por_id)->toBe($this->gerente->id);
});

it('"Auditado" só em revisão com "Revisado" e só em empresa com auditor', function () {
    $r = audAtividade($this->fast);
    audEntrega($r, $this->ana);
    audSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    expect(fn () => audAuditado($r, $this->auditoraFast))->toThrow(RotinaException::class, Auditoria::MSG_FORA_DA_REVISAO);

    $livre = audAtividade($this->livre);
    expect(fn () => audAuditado($livre, $this->gerente))->toThrow(AuthorizationException::class);
});

it('desmarcar "Revisado" desmarca "Auditado", com histórico', function () {
    $r = audRevisada(audAtividade($this->fast));
    audAuditado($r, $this->auditoraFast);

    audRevisado($r, $this->ana, false);
    expect($r->fresh())->revisado_em->toBeNull()->auditado_em->toBeNull()->auditado_por_id->toBeNull();
    expect(audHistorico($r, 'revisado')->valor_novo)->toEqual(['revisado' => false, 'auditado' => false])
        ->and(Rotinas::descrever('revisado', [], ['revisado' => false, 'auditado' => false]))
        ->toBe('Revisão interna: “Revisado” desmarcado (e “Auditado”)');
});

it('mudar de status limpa o "Auditado"; só a conclusão mantém', function () {
    $r = audRevisada(audAtividade($this->fast));
    audAuditado($r, $this->auditoraFast);

    audSalvar($r, $this->ana, ['status' => 'em_andamento']);
    expect($r->fresh())->auditado_em->toBeNull()->revisado_em->toBeNull();
    expect(audHistorico($r, 'status')->valor_novo)->toMatchArray(['status' => 'em_andamento', 'revisado' => false, 'auditado' => false]);
});

it('auditora devolve com motivo: volta a "em andamento", limpa as duas caixas e o motivo vai para o histórico', function () {
    $r = audRevisada(audAtividade($this->fast));
    audAuditado($r, $this->auditoraFast);
    $devolver = fn (?string $motivo, User $u) => app(DevolverAuditoria::class)
        ->executar($r->id, AtualizarRegistro::versao($r->id), $motivo, $u);

    expect(fn () => $devolver('  ', $this->auditoraFast))->toThrow(RotinaException::class, Auditoria::MSG_MOTIVO);
    expect(fn () => $devolver('Valor da guia divergente', $this->ana))->toThrow(AuthorizationException::class);

    $devolver('Valor da guia divergente', $this->auditoraFast);
    expect($r->fresh())->status->toBe('em_andamento')->revisado_em->toBeNull()->auditado_em->toBeNull();
    $h = audHistorico($r, 'status');
    expect($h->usuario_id)->toBe($this->auditoraFast->id)
        ->and($h->valor_novo)->toMatchArray(['status' => 'em_andamento', 'motivo' => 'Valor da guia divergente', 'devolvida_auditoria' => true])
        ->and(Rotinas::descrever('status', $h->valor_anterior, $h->valor_novo))->toContain('devolvida pela auditoria — motivo: Valor da guia divergente');

    expect(fn () => $devolver('De novo', $this->auditoraFast))->toThrow(RotinaException::class, Auditoria::MSG_DEVOLVER_FORA);
});

it('devolução recusa versão desatualizada', function () {
    $r = audRevisada(audAtividade($this->fast));
    expect(fn () => app(DevolverAuditoria::class)->executar($r->id, 'antiga', 'Motivo', $this->auditoraFast))
        ->toThrow(RotinaException::class, 'alterada por outra pessoa');
});

it('folha de empresa com auditor: a entrega só com revisão, "Revisado" e "Auditado"', function () {
    $r = audAtividade($this->fast, 'folha');

    expect(fn () => audEntrega($r, $this->ana))->toThrow(RotinaException::class, 'Empresa com auditoria: ponha em revisão interna, marque “Revisado” e aguarde “Auditado” antes de “Enviada ao cliente”.');

    audSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    expect(fn () => audEntrega($r, $this->ana))->toThrow(RotinaException::class, 'Marque “Revisado” antes de “Enviada ao cliente”.');
    audRevisado($r, $this->ana);
    expect(fn () => audEntrega($r, $this->ana))->toThrow(RotinaException::class, 'aguarde “Auditado”');

    audAuditado($r, $this->auditoraFast);
    expect(audEntrega($r, $this->ana))->toBeTrue()->and(audConcluir($r, $this->ana))->toBeTrue();
});

it('folha que já tinha a entrega marcada: a mensagem manda desmarcar (não há "concluir direto")', function () {
    $r = audAtividade($this->fast, 'folha');
    // Entrega marcada antes de a empresa ganhar auditor.
    DB::table('empresas')->where('id', $this->fast->id)->update(['auditor_id' => null]);
    audEntrega($r, $this->ana);
    DB::table('empresas')->where('id', $this->fast->id)->update(['auditor_id' => $this->auditoraFast->id]);

    expect(fn () => audSalvar($r, $this->ana, ['status' => 'revisao_interna']))
        ->toThrow(RotinaException::class, 'Empresa com auditoria: desmarque “Enviada ao cliente” para pôr em revisão.');
    audEntrega($r, $this->ana, false);
    expect(audSalvar($r, $this->ana, ['status' => 'revisao_interna']))->toBeTrue();
});

it('retirar o auditor: o que aguardava auditoria conclui só com "Revisado"', function () {
    $r = audRevisada(audAtividade($this->fast));
    DB::table('empresas')->where('id', $this->fast->id)->update(['auditor_id' => null]);
    expect(audConcluir($r, $this->ana))->toBeTrue();
});

it('auditora vê só as empresas que audita e não edita', function () {
    $visiveis = Registro::query()->visiveisPara($this->auditoraFast)->pluck('empresa_id')->unique()->values()->all();
    expect($visiveis)->toBe([$this->fast->id]);

    $r = audAtividade($this->fast);
    expect(Gate::forUser($this->auditoraFast)->allows('view', $r))->toBeTrue()
        ->and(Gate::forUser($this->auditoraFast)->allows('update', $r))->toBeFalse()
        ->and(Gate::forUser($this->auditoraFast)->allows('view', audAtividade($this->rural)))->toBeFalse();
    expect(fn () => audSalvar($r, $this->auditoraFast, ['status' => 'em_andamento']))->toThrow(AuthorizationException::class);
    expect(fn () => audRevisado(audRevisada($r), $this->auditoraFast, false))->toThrow(AuthorizationException::class);
});

it('competência fechada: "Auditado" é recusado', function () {
    $r = audRevisada(audAtividade($this->fast));
    app(FecharCompetencia::class)->executar(Competencia::sole(), $this->gerente, true);
    expect(fn () => audAuditado($r, $this->gerente))->toThrow(AuthorizationException::class);
});

it('tela: auditora abre, marca "Auditado" sem recarregar e vê a fila "aguardando auditoria"', function () {
    $r = audRevisada(audAtividade($this->fast));

    $tela = Livewire::actingAs($this->auditoraFast)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->assertSee('Aguardando auditoria')
        ->assertViewHas('totais', fn ($t) => $t[Indicadores::AGUARDANDO_AUDITORIA] === 1)
        ->set('situacao', Indicadores::AGUARDANDO_AUDITORIA)
        ->assertSee('FAST COMERCIO LTDA')
        ->call('abrir', $r->id)
        ->assertSeeHtml('wire:change="marcarAuditado($event.target.checked)"')
        ->assertSee('Devolver')
        ->call('marcarAuditado', true)
        ->assertSet('erro', null)
        ->assertSee('Auditado por Fabiana');
    expect($r->fresh()->auditado_por_id)->toBe($this->auditoraFast->id);

    $tela->call('fecharPainel')->set('situacao', '')->assertSeeHtml('Revisão interna — revisado e auditado');
});

it('tela: colaborador não marca "Auditado" nem devolve; vê o aviso de auditoria ao concluir', function () {
    $r = audRevisada(audAtividade($this->fast));

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->assertDontSee('Devolver para correção')
        ->set('status', 'concluida')
        ->assertSee(Auditoria::MSG_CONCLUIR)
        ->call('marcarAuditado', true)->assertForbidden();
});

it('tela: auditora devolve pelo painel', function () {
    $r = audRevisada(audAtividade($this->fast));

    Livewire::actingAs($this->auditoraFast)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->set('motivoDevolucao', 'Base de cálculo errada')
        ->call('devolverAuditoria')
        ->assertSet('erro', null)
        ->assertSet('status', 'em_andamento')
        ->assertSee('Devolvida para correção');
    expect($r->fresh()->status)->toBe('em_andamento');
});

it('alteração em massa: concluir lista e recusa as de empresa com auditor sem "Auditado"', function () {
    $semAuditoria = audRevisada(audAtividade($this->fast));
    $livre = audAtividade($this->livre);
    audEntrega($livre, $this->ana);

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('iniciarMassa')->set('massaServico', 'fgts')
        ->set('massaSelecionadas', [(string) $semAuditoria->id, (string) $livre->id])
        ->set('massaStatus', 'concluida')->set('massaDataConclusao', '2026-11-23')->set('massaEntregaConfirmada', true)
        ->call('revisarMassa')
        ->assertSet('massaConfirmacao.semAuditoria', [['id' => $semAuditoria->id, 'codigo' => '201', 'razao_social' => 'FAST COMERCIO LTDA']])
        ->assertSee('1 atividade(s) de empresa com auditoria ainda sem “Auditado” serão recusadas')
        ->call('aplicarMassa');

    expect($semAuditoria->fresh()->status)->toBe('revisao_interna')
        ->and($livre->fresh()->status)->toBe('concluida');
});

it('desfazer a conclusão limpa o "Auditado" e a nova conclusão exige auditoria de novo', function () {
    $r = audRevisada(audAtividade($this->fast));
    audAuditado($r, $this->auditoraFast);
    audConcluir($r, $this->ana);

    audSalvar($r, $this->gerente, ['status' => 'em_andamento', 'motivo' => 'Guia retificada']);
    expect($r->fresh())->auditado_em->toBeNull()->revisado_em->toBeNull();
    expect(fn () => audConcluir($r, $this->gerente))->toThrow(RotinaException::class, Auditoria::MSG_CONCLUIR);
});

it('alteração em massa: concluir direto de "em andamento" em empresa com auditor é listado e recusado', function () {
    $r = audAtividade($this->fast);
    audEntrega($r, $this->ana);
    audSalvar($r, $this->ana, ['status' => 'em_andamento']);

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('iniciarMassa')->set('massaServico', 'fgts')
        ->set('massaSelecionadas', [(string) $r->id])
        ->set('massaStatus', 'concluida')->set('massaDataConclusao', '2026-11-23')->set('massaEntregaConfirmada', true)
        ->call('revisarMassa')
        ->assertSet('massaConfirmacao.semAuditoria', [['id' => $r->id, 'codigo' => '201', 'razao_social' => 'FAST COMERCIO LTDA']])
        ->call('aplicarMassa');
    expect($r->fresh()->status)->toBe('em_andamento');
});

it('alteração em massa: marcar a entrega da folha de empresa com auditor fora da revisão é recusado', function () {
    $r = audAtividade($this->fast, 'folha');
    $etapa = (int) DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.indica_entrega', true)->value('re.etapa_id');

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('iniciarMassa')->set('massaServico', 'folha')
        ->set('massaSelecionadas', [(string) $r->id])
        ->set("massaEtapas.{$etapa}", 'marcar')
        ->call('revisarMassa')->assertSet('massaPasso', 'confirmacao')
        ->call('aplicarMassa')
        ->assertSee('aguarde “Auditado” antes de “Enviada ao cliente”');
    expect(DB::table('registro_etapas')->where('registro_id', $r->id)->where('etapa_id', $etapa)->value('concluida'))->toBeFalse();
});

it('motivo de devolução passa pelo filtro LGPD', function () {
    $r = audRevisada(audAtividade($this->fast));
    expect(fn () => app(DevolverAuditoria::class)->executar($r->id, AtualizarRegistro::versao($r->id), 'senha do portal: 1234', $this->auditoraFast))
        ->toThrow(RotinaException::class);
    expect($r->fresh()->status)->toBe('revisao_interna');
});

it('gerência mexe na entrega da folha já concluída de empresa com auditor', function () {
    $r = audAtividade($this->fast, 'folha');
    audSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    audRevisado($r, $this->ana);
    audAuditado($r, $this->auditoraFast);
    audEntrega($r, $this->ana);
    audConcluir($r, $this->ana);

    expect(audEntrega($r, $this->gerente, false))->toBeTrue()->and(audEntrega($r, $this->gerente))->toBeTrue();
});

it('tela: sem "Revisado", a caixa "Auditado" fica bloqueada e diz por quê', function () {
    $r = audAtividade($this->fast);
    audEntrega($r, $this->ana);
    audSalvar($r, $this->ana, ['status' => 'revisao_interna']);

    Livewire::actingAs($this->auditoraFast)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->assertSee('Aguardando “Revisado” · auditor: Fabiana')
        ->assertSeeHtml('disabled  title="Aguardando “Revisado”"');
});
