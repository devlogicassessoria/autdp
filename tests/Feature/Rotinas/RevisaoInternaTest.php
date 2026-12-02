<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Painel\ResumoPainel;
use App\Domain\Rotinas\AlteracaoEmMassa;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AplicarEmMassa;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\MarcarRevisado;
use App\Domain\Rotinas\RotinaException;
use App\Livewire\Painel;
use App\Livewire\Rotinas;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Revisão interna (decisão de 30/11/2026, regras §3): status não final, entre aguardando documentação e concluída;
| entrar nela exige a etapa de entrega marcada (para todos); concluir a partir dela segue as regras de conclusão.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id]);
    $this->alfa2 = Empresa::factory()->create(['codigo' => '102', 'razao_social' => 'ALFA DOIS LTDA', 'analista_id' => $this->ana->id]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function rvAtividade(Empresa $e, string $servico = 'fgts'): Registro
{
    return Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $servico)->sole();
}

function rvSalvar(Registro $r, User $u, array $dados = [], string $hoje = '2026-11-23'): bool
{
    $r->refresh();

    return app(AtualizarRegistro::class)->executar($r->id, $u, new AlteracaoRegistro(...$dados + [
        'versao' => AtualizarRegistro::versao($r->id),
        'status' => $r->status,
        'pendencias' => $r->pendencias,
        'observacoes' => $r->observacoes,
        'responsavelId' => $r->responsavel_id,
    ]), $hoje);
}

function rvEtapaEntrega(Registro $r): int
{
    return (int) DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.indica_entrega', true)->value('re.etapa_id');
}

function rvMarcarEntrega(Registro $r, User $u): void
{
    app(MarcarEtapa::class)->executar($r->id, rvEtapaEntrega($r), true, $u);
}

it('o enum status_atividade tem revisao_interna antes de concluida', function () {
    $valores = DB::selectOne('SELECT enum_range(NULL::status_atividade)::text AS v')->v;

    expect($valores)->toBe('{pendente,aguardando_documentacao,em_andamento,revisao_interna,concluida,suspensa,nao_aplicavel}')
        ->and(DB::table('migrations')->where('migration', '2026_11_30_100000_add_revisao_interna_to_status_atividade')->exists())->toBeTrue();
});

it('entrar em revisão exige a etapa de entrega marcada — colaborador e gerente', function (string $quem) {
    $u = $this->{$quem};
    $r = rvAtividade($this->alfa);

    expect(fn () => rvSalvar($r, $u, ['status' => 'revisao_interna']))
        ->toThrow(RotinaException::class, 'Marque a etapa “Enviada ao cliente” antes de pôr em revisão interna.');
    expect($r->fresh()->status)->toBe('pendente');

    rvMarcarEntrega($r, $u);
    expect(rvSalvar($r, $u, ['status' => 'revisao_interna']))->toBeTrue();
    expect($r->fresh()->status)->toBe('revisao_interna');
    expect(Historico::query()->where('entidade', 'registro')->where('entidade_id', $r->id)->where('acao', 'status')->latest('id')->first())
        ->valor_anterior->toBe(['status' => 'pendente'])
        ->valor_novo->toBe(['status' => 'revisao_interna']);
})->with(['ana', 'gerente']);

it('gerente não entra em revisão sem a etapa de entrega nem com a segunda confirmação de conclusão', function () {
    $r = rvAtividade($this->alfa);
    expect(fn () => rvSalvar($r, $this->gerente, ['status' => 'revisao_interna', 'semEtapaEntrega' => true]))
        ->toThrow(RotinaException::class, 'antes de pôr em revisão interna');
});

it('revisão não é final: vencida conta como em atraso', function () {
    $r = rvAtividade($this->alfa, 'd13a');          // prazo 25/11
    rvMarcarEntrega($r, $this->ana);
    rvSalvar($r, $this->ana, ['status' => 'revisao_interna']);

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->assertViewHas('totais', fn ($t) => ($t['revisao_interna'] ?? 0) === 1 && ($t['em_atraso'] ?? 0) === 0);

    $this->travelTo('2026-11-26 09:00:00');
    // Totais pelo status gravado (incluem os vencidos); "em atraso" à parte, sobrepondo:
    // a da ALFA (em revisão) e a da ALFA DOIS (pendente). Clicar "Revisão interna" lista a mesma 1.
    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->assertViewHas('totais', fn ($t) => $t['revisao_interna'] === 1 && $t['em_atraso'] === 2 && $t['pendente'] === 11)
        ->call('alternarSituacao', 'revisao_interna')
        ->assertSee('ALFA COMERCIO LTDA')->assertDontSee('ALFA DOIS LTDA');
});

it('data sugerida nunca antes do 1º dia da competência', function () {
    $r = rvAtividade($this->alfa);
    rvMarcarEntrega($r, $this->ana);
    rvSalvar($r, $this->ana, ['status' => 'revisao_interna']);
    // Etapa marcada antes do início da competência (ex.: guia adiantada): a sugestão vai para 01/11.
    DB::table('registro_etapas')->where('registro_id', $r->id)->where('etapa_id', rvEtapaEntrega($r))
        ->update(['concluida_em' => '2026-10-28 15:00:00-03']);
    app(MarcarRevisado::class)->executar($r->id, true, $this->ana);      // concluir da revisão exige "Revisado" (02/12/2026)

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)->assertSet('dataConclusao', '2026-11-01')
        ->set('status', 'concluida')->set('entregaConfirmada', true)
        ->call('salvar')->assertSee('Alterações salvas.');
    expect($r->fresh()->data_conclusao->format('Y-m-d'))->toBe('2026-11-01');
});

it('concluir a partir da revisão sugere a data da etapa de entrega e segue as regras de conclusão', function () {
    $r = rvAtividade($this->alfa);
    $this->travelTo('2026-11-24 15:00:00');
    rvMarcarEntrega($r, $this->ana);
    rvSalvar($r, $this->ana, ['status' => 'revisao_interna'], '2026-11-24');
    app(MarcarRevisado::class)->executar($r->id, true, $this->gerente);  // concluir da revisão exige "Revisado" (02/12/2026)
    $this->travelTo('2026-11-26 09:00:00');

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->assertSet('dataConclusao', '2026-11-24')
        ->set('status', 'concluida')
        ->assertSee('Data de conclusão')
        ->call('salvar')
        ->assertSee('Para concluir, confirme que a entrega/transmissão foi feita.')
        ->set('dataConclusao', '2026-11-27')
        ->set('entregaConfirmada', true)
        ->call('salvar')
        ->assertSee('A data de conclusão não pode ser futura.')
        ->set('dataConclusao', '2026-11-24')
        ->call('salvar')
        ->assertSee('Alterações salvas.');

    expect($r->fresh())->status->toBe('concluida')->entrega_confirmada->toBeTrue()
        ->and($r->fresh()->data_conclusao->format('Y-m-d'))->toBe('2026-11-24');
});

it('fora da revisão a data sugerida continua sendo hoje', function () {
    $r = rvAtividade($this->alfa);
    $this->travelTo('2026-11-24 15:00:00');
    rvMarcarEntrega($r, $this->ana);
    $this->travelTo('2026-11-26 09:00:00');

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)->assertSet('dataConclusao', '2026-11-26');
});

it('a tela avisa a etapa que falta ao escolher revisão interna', function () {
    $r = rvAtividade($this->alfa);
    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => Competencia::sole()])
        ->call('abrir', $r->id)
        ->assertSee('Revisão interna')
        ->set('status', 'revisao_interna')
        ->assertSee('Marque a etapa “Enviada ao cliente” antes de pôr em revisão interna.')
        ->call('salvar')
        ->assertSet('erro', 'Marque a etapa “Enviada ao cliente” antes de pôr em revisão interna.');
});

it('alteração em massa: revisão só nas que têm a etapa de entrega (inclusive marcada no próprio lote)', function (string $quem) {
    $u = $this->{$quem};
    $com = rvAtividade($this->alfa);
    $sem = rvAtividade($this->alfa2);
    rvMarcarEntrega($com, $this->ana);

    $lote = fn (array $regs, array $dados = []) => new AlteracaoEmMassa(...$dados + [
        'competenciaId' => $this->competencia->id, 'servico' => 'fgts',
        'versoes' => collect($regs)->mapWithKeys(fn ($r) => [$r->id => AtualizarRegistro::versao($r->id)])->all(),
        'status' => 'revisao_interna',
    ]);

    $res = app(AplicarEmMassa::class)->executar($u, $lote([$com, $sem], ['semEtapaEntrega' => [$sem->id]]), '2026-11-23');
    expect(array_column($res->aplicadas, 'id'))->toBe([$com->id])
        ->and($res->recusadas[0]['id'])->toBe($sem->id)
        ->and($res->recusadas[0]['motivo'])->toBe('Marque a etapa “Enviada ao cliente” antes de pôr em revisão interna.')
        ->and($com->fresh()->status)->toBe('revisao_interna')
        ->and($sem->fresh()->status)->toBe('pendente');

    // Etapas primeiro, depois o status: marcando a entrega no mesmo lote, entra em revisão.
    $res = app(AplicarEmMassa::class)->executar($u, $lote([$sem], ['etapas' => [rvEtapaEntrega($sem) => true]]), '2026-11-23');
    expect(array_column($res->aplicadas, 'id'))->toBe([$sem->id])
        ->and($sem->fresh()->status)->toBe('revisao_interna');
})->with(['ana', 'gerente']);

it('Painel mostra revisão interna nos totais por obrigação', function () {
    $r = rvAtividade($this->alfa);
    rvMarcarEntrega($r, $this->ana);
    rvSalvar($r, $this->ana, ['status' => 'revisao_interna']);

    $andamento = (new ResumoPainel('2026-11-23'))->andamentoPorServico($this->competencia);
    expect(ResumoPainel::ORDEM)->toBe(['concluida', 'revisao_interna', 'em_andamento', 'aguardando_documentacao', 'pendente', 'suspensa', 'em_atraso'])
        ->and($andamento['fgts']['situacoes']['revisao_interna'])->toBe(1)
        ->and($andamento['fgts']['concluidas'])->toBe(0);

    Livewire::actingAs($this->gerente)->test(Painel::class, ['competencia' => $this->competencia])
        ->assertSee('Revisão interna')
        ->assertSeeHtml('s-revisao_interna');
});
