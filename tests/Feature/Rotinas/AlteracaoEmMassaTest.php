<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Rotinas\AlteracaoEmMassa;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AplicarEmMassa;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\ResultadoEmMassa;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Alteração em massa nas Rotinas (decisão de 30/11/2026, docs/regras-negocio.md §3).
| FGTS tem etapas gerais e etapas próprias da doméstica (§4): bom para conferir o agrupamento por tipo de folha.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-30 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id]);
    $this->alfa2 = Empresa::factory()->create(['codigo' => '102', 'razao_social' => 'ALFA DOIS LTDA', 'analista_id' => $this->ana->id]);
    $this->delta = Empresa::factory()->tipo('domestica')->create(['razao_social' => 'DELTA DOMESTICA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA', 'analista_id' => $this->bruno->id]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function mAtividade(Empresa $empresa, string $servico = 'fgts'): Registro
{
    return Registro::query()->where('empresa_id', $empresa->id)->where('servico_codigo', $servico)->sole();
}

function mEtapa(string $descricao, ?string $tipo = null, string $servico = 'fgts'): int
{
    return (int) DB::table('servico_etapas')->where('servico_codigo', $servico)->where('descricao', $descricao)
        ->when($tipo === null, fn ($q) => $q->whereNull('tipo_folha'), fn ($q) => $q->where('tipo_folha', $tipo))->value('id');
}

function mEtapaMarcada(Registro $r, int $etapa): bool
{
    return (bool) DB::table('registro_etapas')->where('registro_id', $r->id)->where('etapa_id', $etapa)->value('concluida');
}

/**
 * @param  list<Registro|int>  $atividades
 * @param  array<string, mixed>  $dados
 */
function mLote(array $atividades, array $dados = [], string $servico = 'fgts'): AlteracaoEmMassa
{
    $versoes = [];
    foreach ($atividades as $a) {
        $id = $a instanceof Registro ? $a->id : $a;
        $versoes[$id] = AtualizarRegistro::versao($id);
    }

    return new AlteracaoEmMassa(...$dados + [
        'competenciaId' => Competencia::query()->orderBy('referencia')->value('id'),
        'servico' => $servico,
        'versoes' => $versoes,
    ]);
}

function mAplicar(User $u, AlteracaoEmMassa $a): ResultadoEmMassa
{
    return app(AplicarEmMassa::class)->executar($u, $a, '2026-11-30');
}

function mConcluir(Registro $r): void
{
    DB::table('registros')->where('id', $r->id)->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-25']);
}

function mMotivos(ResultadoEmMassa $res): array
{
    return collect($res->recusadas)->mapWithKeys(fn ($l) => [$l['id'] => $l['motivo']])->all();
}

// ---------------------------------------------------------------- aplicação por atividade

it('aplica parcialmente: cada atividade na sua transação, recusas com motivo', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    $delta = mAtividade($this->delta);
    $beta = mAtividade($this->beta);
    mConcluir($alfa2);
    $guia = mEtapa('Guia emitida (FGTS Digital)');

    $res = mAplicar($this->ana, mLote([$alfa, $alfa2, $delta, $beta], ['status' => 'em_andamento', 'etapas' => [$guia => true]]));

    expect(collect($res->aplicadas)->pluck('id')->all())->toBe([$alfa->id])
        ->and($res->semAlteracao)->toBe([])
        ->and(mMotivos($res))->toHaveCount(3)
        ->and(mMotivos($res)[$alfa2->id])->toContain('Atividade concluída')
        ->and(mMotivos($res)[$delta->id])->toContain('Etapa inexistente no tipo de folha desta atividade (domestica)')
        ->and(mMotivos($res)[$beta->id])->toBe('Atividade fora da sua carteira.');

    expect($alfa->fresh()->status)->toBe('em_andamento')->and(mEtapaMarcada($alfa, $guia))->toBeTrue();
    expect($alfa2->fresh()->status)->toBe('concluida');
    expect($delta->fresh()->status)->toBe('pendente');
    expect($beta->fresh()->status)->toBe('pendente')->and(mEtapaMarcada($beta, $guia))->toBeFalse();
    // Fora da carteira: sem código nem razão social no resultado; as da carteira vêm com o nome.
    expect(collect($res->recusadas)->firstWhere('id', $beta->id))->codigo->toBe('—')->razao_social->toBe("Atividade #{$beta->id}");
    expect(collect($res->recusadas)->firstWhere('id', $delta->id))->razao_social->toBe('DELTA DOMESTICA');
});

it('recusa da atividade desfaz as etapas já marcadas nela (tudo ou nada)', function () {
    $alfa = mAtividade($this->alfa);
    $guia = mEtapa('Guia emitida (FGTS Digital)');

    // Etapa marcada, mas aguardando documentação sem pendências: a atividade inteira é recusada.
    $res = mAplicar($this->ana, mLote([$alfa], ['status' => 'aguardando_documentacao', 'etapas' => [$guia => true]]));

    expect(mMotivos($res)[$alfa->id])->toContain('descreva em Pendências');
    expect(mEtapaMarcada($alfa, $guia))->toBeFalse()->and($alfa->fresh()->status)->toBe('pendente');
    expect(Historico::query()->where('entidade', 'registro')->where('entidade_id', $alfa->id)->exists())->toBeFalse();
});

it('aguardando documentação: aplica em quem tem pendências e acrescenta texto', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    DB::table('registros')->where('id', $alfa2->id)->update(['pendencias' => 'Falta a folha de ponto']);

    $res = mAplicar($this->ana, mLote([$alfa, $alfa2], ['status' => 'aguardando_documentacao',
        'pendenciasModo' => AlteracaoEmMassa::ACRESCENTAR, 'pendencias' => 'Falta o extrato do banco']));

    expect($res->recusadas)->toBe([])->and($res->aplicadas)->toHaveCount(2);
    expect($alfa->fresh()->pendencias)->toBe('Falta o extrato do banco');
    expect($alfa2->fresh()->pendencias)->toBe("Falta a folha de ponto\nFalta o extrato do banco");
});

it('substitui observações e conta "sem alteração" quando nada muda', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    DB::table('registros')->where('id', $alfa->id)->update(['observacoes' => 'Antiga']);
    DB::table('registros')->where('id', $alfa2->id)->update(['observacoes' => 'Nova']);

    $res = mAplicar($this->ana, mLote([$alfa, $alfa2], ['observacoesModo' => AlteracaoEmMassa::SUBSTITUIR, 'observacoes' => 'Nova']));

    expect(collect($res->aplicadas)->pluck('id')->all())->toBe([$alfa->id])
        ->and(collect($res->semAlteracao)->pluck('id')->all())->toBe([$alfa2->id]);
    expect($alfa->fresh()->observacoes)->toBe('Nova');
});

it('etapas por tipo de folha: cada atividade recebe as do seu tipo', function () {
    $alfa = mAtividade($this->alfa);
    $delta = mAtividade($this->delta);
    $guia = mEtapa('Guia emitida (FGTS Digital)');
    $dae = mEtapa('DAE emitido (eSocial Doméstico)', 'domestica');

    $res = mAplicar($this->ana, mLote([$alfa, $delta], ['etapas' => [$guia => true, $dae => true]]));

    expect($res->recusadas)->toBe([])->and($res->aplicadas)->toHaveCount(2);
    expect(mEtapaMarcada($alfa, $guia))->toBeTrue()->and(mEtapaMarcada($delta, $dae))->toBeTrue();
    expect(DB::table('registro_etapas')->where('registro_id', $alfa->id)->where('etapa_id', $dae)->exists())->toBeFalse();
});

it('etapa de outro serviço recusa o lote', function () {
    mAplicar($this->ana, mLote([mAtividade($this->alfa)], ['etapas' => [mEtapa('Transmitida', null, 'dctf') => true]]));
})->throws(RotinaException::class, 'Etapa inválida para este serviço.');

it('não aplicável: etapas e status recusados; "não aplicável" não entra na massa', function () {
    $alfa = mAtividade($this->alfa);
    DB::table('registros')->where('id', $alfa->id)->update(['status' => 'nao_aplicavel', 'prazo' => null, 'prazo_base' => null]);
    DB::table('registro_etapas')->where('registro_id', $alfa->id)->delete();

    $res = mAplicar($this->gerente, mLote([$alfa], ['etapas' => [mEtapa('Guia emitida (FGTS Digital)') => true]]));
    expect(mMotivos($res)[$alfa->id])->toBe('Atividade não aplicável: as etapas não se aplicam.');
    $res = mAplicar($this->gerente, mLote([$alfa], ['status' => 'pendente']));
    expect(mMotivos($res)[$alfa->id])->toContain('só na edição individual');

    expect(fn () => mAplicar($this->gerente, mLote([mAtividade($this->alfa2)], ['status' => 'nao_aplicavel', 'motivo' => 'x'])))
        ->toThrow(RotinaException::class, 'Status não permitido');
    expect($alfa->fresh()->status)->toBe('nao_aplicavel');
});

it('concluída fica travada: colaborador não mexe em etapas e ninguém desfaz conclusão pela massa', function () {
    $alfa = mAtividade($this->alfa);
    mConcluir($alfa);
    $guia = mEtapa('Guia emitida (FGTS Digital)');

    $res = mAplicar($this->ana, mLote([$alfa], ['etapas' => [$guia => true]]));
    expect(mMotivos($res)[$alfa->id])->toBe('Atividade concluída: só a gerência altera as etapas.');

    $res = mAplicar($this->gerente, mLote([$alfa], ['status' => 'em_andamento']));
    expect(mMotivos($res)[$alfa->id])->toBe('Atividade concluída: desfazer a conclusão só na edição individual.');

    // Gerente pode marcar etapa de concluída (como na edição individual).
    $res = mAplicar($this->gerente, mLote([$alfa], ['etapas' => [$guia => true]]));
    expect($res->aplicadas)->toHaveCount(1);
    expect($alfa->fresh())->status->toBe('concluida')->data_conclusao->format('Y-m-d')->toBe('2026-11-25');
});

// ---------------------------------------------------------------- conclusão e etapa de entrega

it('conclusão sem a etapa de entrega: colaborador recusado com o nome da etapa; com a etapa no mesmo lote, conclui', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    $conclusao = ['status' => 'concluida', 'dataConclusao' => '2026-11-28', 'entregaConfirmada' => true];

    $res = mAplicar($this->ana, mLote([$alfa], $conclusao + ['semEtapaEntrega' => [$alfa->id]]));
    expect(mMotivos($res)[$alfa->id])->toBe('Marque a etapa “Enviada ao cliente” antes de concluir. Só a gerência conclui sem ela.');
    expect($alfa->fresh()->status)->toBe('pendente');

    // Etapas primeiro, depois status: marcar a entrega no mesmo lote permite concluir.
    $res = mAplicar($this->ana, mLote([$alfa2], $conclusao + ['etapas' => [mEtapa('Enviada ao cliente') => true]]));
    expect($res->aplicadas)->toHaveCount(1);
    expect($alfa2->fresh())->status->toBe('concluida')->entrega_confirmada->toBeTrue()
        ->data_conclusao->format('Y-m-d')->toBe('2026-11-28');
});

it('gerente conclui sem a etapa de entrega só com a segunda confirmação do lote, gravada no histórico de cada uma', function () {
    $alfa = mAtividade($this->alfa);
    $beta = mAtividade($this->beta);
    $conclusao = ['status' => 'concluida', 'dataConclusao' => '2026-11-28', 'entregaConfirmada' => true];

    expect(app(AplicarEmMassa::class)->semEtapaEntrega($this->gerente, $this->competencia->id, 'fgts', [$alfa->id, $beta->id], []))
        ->toHaveCount(2)->each(fn ($l) => $l->etapa->toBe('Enviada ao cliente'));

    $res = mAplicar($this->gerente, mLote([$alfa, $beta], $conclusao));
    expect(mMotivos($res))->toHaveCount(2)->and(mMotivos($res)[$alfa->id])->toContain('Confirme para concluir mesmo assim');

    // A confirmação vale só para as atividades mostradas na revisão.
    $res = mAplicar($this->gerente, mLote([$alfa, $beta], $conclusao + ['semEtapaEntrega' => [$alfa->id]]));
    expect(collect($res->aplicadas)->pluck('id')->all())->toBe([$alfa->id])
        ->and(mMotivos($res)[$beta->id])->toContain('Confirme para concluir mesmo assim');

    $res = mAplicar($this->gerente, mLote([$beta], $conclusao + ['semEtapaEntrega' => [$beta->id]]));
    expect($res->aplicadas)->toHaveCount(1);
    foreach ([$alfa, $beta] as $r) {
        $h = Historico::query()->where('entidade', 'registro')->where('entidade_id', $r->id)->where('acao', 'status')->sole();
        expect($h->valor_novo)->toMatchArray(['status' => 'concluida', 'sem_etapa_entrega' => 'Enviada ao cliente', 'em_massa' => true]);
    }
});

it('semEtapaEntrega: etapa de entrega que o próprio lote desmarca conta como não marcada', function () {
    $alfa = mAtividade($this->alfa);
    $entrega = mEtapa('Enviada ao cliente');
    app(MarcarEtapa::class)->executar($alfa->id, $entrega, true, $this->ana);
    $servico = app(AplicarEmMassa::class);

    expect($servico->semEtapaEntrega($this->ana, $this->competencia->id, 'fgts', [$alfa->id], []))->toBe([])
        ->and($servico->semEtapaEntrega($this->ana, $this->competencia->id, 'fgts', [$alfa->id], [$entrega => false]))
        ->toHaveCount(1);
});

it('recusa o lote inteiro, sem gravar nada', function (array $dados, string $erro) {
    $alfa = mAtividade($this->alfa);
    expect(fn () => mAplicar($this->ana, mLote([$alfa], $dados)))->toThrow(RotinaException::class, $erro);
    expect($alfa->fresh()->status)->toBe('pendente');
    expect(Historico::query()->where('entidade', 'registro')->exists())->toBeFalse();
})->with([
    'conclusão sem confirmação' => [['status' => 'concluida', 'dataConclusao' => '2026-11-28'], 'confirme que a entrega'],
    'conclusão sem data' => [['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => ''], 'Informe a data de conclusão'],
    'data futura' => [['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-12-01'], 'não pode ser futura'],
    'data inválida' => [['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-02-30'], 'Data de conclusão inválida'],
    'data antes da competência' => [['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-10-31'], 'anterior ao início da competência'],
    'suspensa sem motivo' => [['status' => 'suspensa', 'motivo' => '  '], 'Informe o motivo da suspensão'],
    'motivo com senha' => [['status' => 'suspensa', 'motivo' => 'cliente passou a senha 1234'], 'LGPD'],
    'pendência com CID' => [['pendenciasModo' => AlteracaoEmMassa::SUBSTITUIR, 'pendencias' => 'Atestado CID F32'], 'LGPD'],
    'nada a alterar' => [[], 'Escolha ao menos uma alteração'],
    'acrescentar vazio' => [['observacoesModo' => AlteracaoEmMassa::ACRESCENTAR, 'observacoes' => ' '], 'informe o texto a acrescentar'],
]);

it('recusa o lote sem seleção ou sem serviço', function () {
    expect(fn () => mAplicar($this->ana, mLote([], ['status' => 'em_andamento'])))->toThrow(RotinaException::class, 'Selecione ao menos uma empresa');
    expect(fn () => mAplicar($this->ana, mLote([mAtividade($this->alfa)], ['status' => 'em_andamento'], servico: '')))->toThrow(RotinaException::class, 'Escolha o serviço');
});

it('suspende o lote com um motivo único no histórico de cada atividade', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    $res = mAplicar($this->ana, mLote([$alfa, $alfa2], ['status' => 'suspensa', 'motivo' => 'Cliente pediu para aguardar']));
    expect($res->aplicadas)->toHaveCount(2);
    foreach ([$alfa, $alfa2] as $r) {
        expect($r->fresh()->status)->toBe('suspensa');
        expect(Historico::query()->where('entidade_id', $r->id)->where('acao', 'status')->sole()->valor_novo['motivo'])->toBe('Cliente pediu para aguardar');
    }
});

it('competência fechada e visualizador: lote recusado', function () {
    $alfa = mAtividade($this->alfa);
    $v = User::factory()->visualizador()->create();
    expect(fn () => mAplicar($v, mLote([$alfa], ['status' => 'em_andamento'])))->toThrow(AuthorizationException::class);

    app(FecharCompetencia::class)->executar($this->competencia, $this->gerente, true);
    expect(fn () => mAplicar($this->gerente, mLote([$alfa], ['status' => 'em_andamento'])))->toThrow(RotinaException::class, 'Competência fechada');
    expect($alfa->fresh()->status)->toBe('pendente');
});

it('atividade alterada por outra pessoa depois de montar a seleção é recusada', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    $lote = mLote([$alfa, $alfa2], ['status' => 'em_andamento']);

    app(AtualizarRegistro::class)->executar($alfa->id, $this->gerente, new AlteracaoRegistro(
        versao: AtualizarRegistro::versao($alfa->id), status: 'pendente', observacoes: 'Mexida', responsavelId: $this->ana->id));

    $res = mAplicar($this->ana, $lote);
    expect(mMotivos($res)[$alfa->id])->toContain('Alterada por outra pessoa')
        ->and(collect($res->aplicadas)->pluck('id')->all())->toBe([$alfa2->id]);
    expect($alfa->fresh()->status)->toBe('pendente');
});

it('id de outro serviço ou de outra competência é recusado', function () {
    $folha = mAtividade($this->alfa, 'folha');
    $res = mAplicar($this->gerente, mLote([$folha, mAtividade($this->alfa)], ['status' => 'em_andamento']));
    expect(mMotivos($res)[$folha->id])->toBe('A atividade não é desta competência e deste serviço.')
        ->and($res->aplicadas)->toHaveCount(1);
    expect($folha->fresh()->status)->toBe('pendente');
});

it('histórico: uma linha por atividade e ação, com o lote e sem os textos; prazo intacto', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    $prazos = fn () => Registro::query()->whereKey([$alfa->id, $alfa2->id])->orderBy('id')->get(['prazo', 'prazo_base'])->toArray();
    $antes = $prazos();
    $guia = mEtapa('Guia emitida (FGTS Digital)');

    $res = mAplicar($this->ana, mLote([$alfa, $alfa2], ['status' => 'em_andamento', 'etapas' => [$guia => true],
        'pendenciasModo' => AlteracaoEmMassa::SUBSTITUIR, 'pendencias' => 'Texto que não vai para o histórico']));

    expect($res->aplicadas)->toHaveCount(2)->and($prazos())->toBe($antes);
    foreach ([$alfa, $alfa2] as $r) {
        $linhas = Historico::query()->where('entidade', 'registro')->where('entidade_id', $r->id)->orderBy('id')->get();
        expect($linhas->pluck('acao')->all())->toBe(['etapa', 'status', 'anotacoes']);
        foreach ($linhas as $h) {
            expect($h->valor_novo['lote'])->toBe($res->lote)->and($h->valor_novo['em_massa'])->toBeTrue()
                ->and($h->usuario_id)->toBe($this->ana->id)
                ->and(json_encode($h->valor_novo))->not->toContain('Texto que não vai');
        }
        expect(Rotinas::descrever('status', $linhas[1]->valor_anterior, $linhas[1]->valor_novo))
            ->toBe('Status: Pendente → Em andamento (alteração em massa)');
    }
});

// ---------------------------------------------------------------- tela

function mTela(User $u, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($u)->test(Rotinas::class, ['competencia' => Competencia::sole()]);
}

it('tela: gerente escolhe serviço, marca todas, confere e aplica; quadro e totais atualizam sem recarregar', function () {
    $t = mTela($this->gerente)
        ->assertSee('Alterar em massa')
        ->call('iniciarMassa')
        ->set('massaServico', 'fgts')
        ->assertSet('massaAtividades', fn ($l) => count($l) === 4)
        ->assertSee('Tipo de folha domestica')                     // etapas agrupadas por tipo
        ->call('marcarTodasMassa')
        ->set('massaStatus', 'em_andamento')
        ->call('revisarMassa')
        ->assertSet('massaErro', null)
        ->assertSet('massaPasso', 'confirmacao')
        ->assertSee('4 atividade(s)')
        ->assertSee(['101 — ALFA COMERCIO LTDA', '202 — BETA SERVICOS LTDA'])
        ->assertSeeHtml('wire:loading wire:target="aplicarMassa"');

    expect(Registro::query()->where('status', 'em_andamento')->count())->toBe(0);   // confirmar ainda não gravou

    $t->call('aplicarMassa')
        ->assertSet('massaPasso', 'resultado')
        ->assertSee('4 aplicada(s) · 0 sem alteração · 0 recusada(s).')
        ->assertViewHas('totais', fn ($tt) => ($tt['em_andamento'] ?? 0) === 4);
    expect(Registro::query()->where('servico_codigo', 'fgts')->where('status', 'em_andamento')->count())->toBe(4);
    // Versões recarregadas: um novo lote não acusa conflito.
    $t->call('novaMassa')->call('marcarTodasMassa')->set('massaStatus', 'pendente')->call('revisarMassa')->call('aplicarMassa')
        ->assertSee('4 aplicada(s) · 0 sem alteração · 0 recusada(s).');
});

it('tela: colaborador lista só a carteira; id forjado não vaza nome nem etapa e não é alterado', function () {
    $beta = mAtividade($this->beta);
    $alfa = mAtividade($this->alfa);
    app(MarcarEtapa::class)->executar($alfa->id, mEtapa('Enviada ao cliente'), true, $this->ana);
    $dezembro = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-11-30');
    $alfaDezembro = Registro::query()->where('competencia_id', $dezembro->id)->where('empresa_id', $this->alfa->id)->where('servico_codigo', 'fgts')->sole();

    // BETA (outra carteira, mesmo serviço) concluiria sem a etapa de entrega; a de dezembro é de outra competência.
    $t = Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => $this->competencia])
        ->call('iniciarMassa')->set('massaServico', 'fgts')
        ->assertSet('massaAtividades', fn ($l) => collect($l)->pluck('razao_social')->sort()->values()->all() === ['ALFA COMERCIO LTDA', 'ALFA DOIS LTDA', 'DELTA DOMESTICA'])
        ->set('massaSelecionadas', [(string) $alfa->id, (string) $beta->id, (string) $alfaDezembro->id])
        ->set('massaStatus', 'concluida')->set('massaDataConclusao', '2026-11-30')->set('massaEntregaConfirmada', true)
        ->call('revisarMassa')
        ->assertSet('massaPasso', 'confirmacao')
        ->assertSee('1 atividade(s)')
        ->assertDontSee('BETA SERVICOS LTDA')->assertDontSee('Enviada ao cliente');

    $t->call('aplicarMassa')
        ->assertSee('1 aplicada(s) · 0 sem alteração · 0 recusada(s).')
        ->assertDontSee('BETA SERVICOS LTDA')->assertDontSee('Enviada ao cliente');
    expect($beta->fresh()->status)->toBe('pendente')->and($alfaDezembro->fresh()->status)->toBe('pendente')
        ->and($alfa->fresh()->status)->toBe('concluida');

    // Direto no serviço, com versões certas: recusadas como "Atividade #id", sem nome e sem etapa.
    expect(app(AplicarEmMassa::class)->semEtapaEntrega($this->ana, $this->competencia->id, 'fgts', [$beta->id, $alfaDezembro->id], []))->toBe([]);
    $res = mAplicar($this->ana, mLote([$beta, $alfaDezembro], ['competenciaId' => $this->competencia->id, 'status' => 'em_andamento']));
    expect(mMotivos($res))->toBe([
        $beta->id => 'Atividade fora da sua carteira.',
        $alfaDezembro->id => 'A atividade não é desta competência e deste serviço.',
    ]);
    expect(json_encode($res->toArray(), JSON_UNESCAPED_UNICODE))->not->toContain('BETA')->not->toContain('ALFA')->not->toContain('Enviada ao cliente');
    expect($beta->fresh()->status)->toBe('pendente')->and($alfaDezembro->fresh()->status)->toBe('pendente');
});

it('tela: respeita os filtros atuais na lista de empresas', function () {
    mTela($this->gerente, ['tipoFolha' => 'domestica'])->call('iniciarMassa')->set('massaServico', 'fgts')
        ->assertSet('massaAtividades', fn ($l) => collect($l)->pluck('razao_social')->all() === ['DELTA DOMESTICA']);
    mTela($this->gerente, ['busca' => 'alfa'])->call('iniciarMassa')->set('massaServico', 'fgts')
        ->assertSet('massaAtividades', fn ($l) => count($l) === 2);
});

it('tela: erro do lote aparece e nada é gravado; gerente vê a segunda confirmação da etapa de entrega', function () {
    $t = mTela($this->gerente)->call('iniciarMassa')->set('massaServico', 'fgts')->call('marcarTodasMassa')
        ->set('massaStatus', 'concluida')
        ->assertSee('Confirmo que a entrega/transmissão foi feita em todas as empresas marcadas')
        ->call('revisarMassa')
        ->assertSet('massaErro', 'Para concluir, confirme que a entrega/transmissão foi feita.')
        ->assertSet('massaPasso', 'selecao')
        ->set('massaEntregaConfirmada', true)
        ->call('revisarMassa')
        ->assertSet('massaPasso', 'confirmacao')
        ->assertSee('Concluir mesmo sem a etapa de entrega');

    $t->call('aplicarMassa')->assertSee('0 aplicada(s) · 0 sem alteração · 4 recusada(s).');
    expect(Registro::query()->where('status', 'concluida')->count())->toBe(0);
});

it('tela: competência fechada e visualizador não têm o botão nem o modo', function () {
    $v = User::factory()->visualizador()->create();
    mTela($v)->assertDontSee('Alterar em massa')->call('iniciarMassa')->assertForbidden();

    app(FecharCompetencia::class)->executar($this->competencia, $this->gerente, true);
    mTela($this->gerente)->assertDontSee('Alterar em massa')->call('iniciarMassa')->assertForbidden();
});

it('tela: id fora da seleção montada é descartado', function () {
    $alfa = mAtividade($this->alfa);
    // ALFA fica fora da lista por causa do filtro, mas é da carteira da Ana.
    mTela($this->ana, ['tipoFolha' => 'domestica'])->call('iniciarMassa')->set('massaServico', 'fgts')
        ->set('massaSelecionadas', [(string) $alfa->id])
        ->set('massaStatus', 'em_andamento')
        ->call('revisarMassa')
        ->assertSet('massaErro', 'Selecione ao menos uma empresa.')
        ->assertSet('massaPasso', 'selecao');
    expect($alfa->fresh()->status)->toBe('pendente');

    // No serviço, id sem versão (fora da seleção) é recusado.
    $res = mAplicar($this->ana, new AlteracaoEmMassa(competenciaId: $this->competencia->id, servico: 'fgts', versoes: [$alfa->id => null], status: 'em_andamento'));
    expect(mMotivos($res)[$alfa->id])->toBe('A atividade não estava na seleção montada na tela; recarregue a seleção.');
});

it('limite de atividades por lote: recusa o lote inteiro; "marcar todas" marca só até o limite', function () {
    expect(AlteracaoEmMassa::LIMITE)->toBe(100);
    $ids = array_fill_keys(range(1, AlteracaoEmMassa::LIMITE + 1), '2026-11-30 10:00:00');
    expect(fn () => mAplicar($this->gerente, new AlteracaoEmMassa(competenciaId: $this->competencia->id, servico: 'fgts', versoes: $ids, status: 'em_andamento')))
        ->toThrow(RotinaException::class, 'Selecione no máximo 100 atividades por vez.');

    Empresa::factory()->count(98)->create();
    app(GeradorRegistros::class)->gerar($this->competencia);   // 102 atividades de FGTS
    $t = mTela($this->gerente)->call('iniciarMassa')->set('massaServico', 'fgts')
        ->assertSee('Máximo de 100 atividades por lote.')
        ->call('marcarTodasMassa')
        ->assertSet('massaSelecionadas', fn ($s) => count($s) === 100)
        ->assertSee('Marcadas as primeiras 100 de 102');
    // Marcando à mão as 102 (caixa por caixa), o lote é recusado inteiro.
    $t->set('massaSelecionadas', array_map(fn ($a) => (string) $a['id'], $t->get('massaAtividades')))
        ->set('massaStatus', 'em_andamento')
        ->call('revisarMassa')
        ->assertSet('massaErro', 'Selecione no máximo 100 atividades por vez.');
    expect(Registro::query()->where('status', 'em_andamento')->count())->toBe(0);
});

it('tela: formulário mexido depois da revisão não é aplicado (409)', function () {
    $t = mTela($this->gerente)->call('iniciarMassa')->set('massaServico', 'fgts')->call('marcarTodasMassa')
        ->set('massaStatus', 'em_andamento')->call('revisarMassa')->assertSet('massaPasso', 'confirmacao')
        ->set('massaStatus', 'suspensa')->set('massaMotivo', 'Trocado depois')
        ->call('aplicarMassa')->assertStatus(409);
    expect(Registro::query()->whereIn('status', ['em_andamento', 'suspensa'])->count())->toBe(0);

    // Seleção trocada depois da revisão também.
    mTela($this->gerente)->call('iniciarMassa')->set('massaServico', 'fgts')->call('marcarTodasMassa')
        ->set('massaStatus', 'em_andamento')->call('revisarMassa')
        ->set('massaSelecionadas', [(string) mAtividade($this->alfa)->id])
        ->call('aplicarMassa')->assertStatus(409);
    expect(Registro::query()->where('status', 'em_andamento')->count())->toBe(0);
});

it('tela: revisar só no passo de seleção', function () {
    mTela($this->gerente)->call('revisarMassa')->assertStatus(409);
});

it('substituir com texto vazio apaga, e a confirmação avisa', function () {
    $alfa = mAtividade($this->alfa);
    DB::table('registros')->where('id', $alfa->id)->update(['observacoes' => 'Antiga']);

    mTela($this->ana)->call('iniciarMassa')->set('massaServico', 'fgts')
        ->set('massaSelecionadas', [(string) $alfa->id])
        ->set('massaObservacoesModo', AlteracaoEmMassa::SUBSTITUIR)->set('massaObservacoes', '')
        ->call('revisarMassa')
        ->assertSee('Apagar as observações atuais')
        ->call('aplicarMassa')
        ->assertSee('1 aplicada(s)');
    expect($alfa->fresh()->observacoes)->toBeNull();
});

it('erro de banco numa atividade recusa só ela, com mensagem genérica, e o lote segue', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    DB::unprepared(<<<SQL
        CREATE FUNCTION teste_falha_registro() RETURNS trigger LANGUAGE plpgsql AS \$\$
        BEGIN
            IF NEW.id = {$alfa->id} THEN RAISE EXCEPTION 'falha simulada'; END IF;
            RETURN NEW;
        END \$\$;
        CREATE TRIGGER teste_falha_registro BEFORE UPDATE ON registros FOR EACH ROW EXECUTE FUNCTION teste_falha_registro();
        SQL);

    $res = mAplicar($this->ana, mLote([$alfa, $alfa2], ['status' => 'em_andamento', 'etapas' => [mEtapa('Guia emitida (FGTS Digital)') => true]]));

    expect(mMotivos($res)[$alfa->id])->toStartWith('Erro ao gravar esta atividade')
        ->and(collect($res->aplicadas)->pluck('id')->all())->toBe([$alfa2->id]);
    expect($alfa->fresh()->status)->toBe('pendente')->and(mEtapaMarcada($alfa, mEtapa('Guia emitida (FGTS Digital)')))->toBeFalse();
    expect($alfa2->fresh()->status)->toBe('em_andamento');
});

it('confere a carteira uma vez por atividade, não a cada etapa', function () {
    $alfa = mAtividade($this->alfa);
    $alfa2 = mAtividade($this->alfa2);
    $etapas = [mEtapa('Guia emitida (FGTS Digital)') => true, mEtapa('Salva na pasta') => true, mEtapa('Enviada ao cliente') => true];

    DB::enableQueryLog();
    $res = mAplicar($this->ana, mLote([$alfa, $alfa2], ['status' => 'em_andamento', 'etapas' => $etapas]));
    $consultas = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'empresa_visivel'))->count();
    DB::disableQueryLog();

    expect($res->aplicadas)->toHaveCount(2)
        ->and($consultas)->toBe(3);   // 1 do lote + 1 por atividade, sob a trava
});

it('painel aberto fecha se o colaborador deixa de ver a atividade', function () {
    $alfa = mAtividade($this->alfa);
    $t = mTela($this->ana)->call('abrir', $alfa->id)->assertSet('registroId', $alfa->id);

    DB::table('empresas')->where('id', $this->alfa->id)->update(['analista_id' => $this->bruno->id]);
    DB::table('registros')->where('empresa_id', $this->alfa->id)->update(['responsavel_id' => $this->bruno->id]);

    $t->call('irParaPagina', 1)->assertSet('registroId', null)->assertDontSee('ALFA COMERCIO LTDA');
});

it('tela: não aplica sem passar pela confirmação', function () {
    mTela($this->gerente)->call('iniciarMassa')->set('massaServico', 'fgts')->call('marcarTodasMassa')
        ->set('massaStatus', 'em_andamento')->call('aplicarMassa')->assertStatus(409);
    expect(Registro::query()->where('status', 'em_andamento')->count())->toBe(0);
});
