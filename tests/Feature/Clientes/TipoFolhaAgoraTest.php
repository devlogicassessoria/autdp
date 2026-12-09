<?php

use App\Domain\Clientes\SalvarCliente;
use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\GeradorRegistros;
use App\Livewire\Clientes;
use App\Livewire\Rotinas;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Troca de tipo de folha com competência aberta (08/12/2026, docs/regras-negocio.md §6b):
 * a gerência escolhe, num pop-up, se a troca vale já nas competências abertas ou só a partir da próxima.
 */

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id]);
    $this->nov = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function trocarTipo(Empresa $e, string $tipo, bool $agora): array
{
    return trocarTipoComo($e, $tipo, test()->gerente, $agora);
}

function trocarTipoComo(Empresa $e, string $tipo, User $autor, bool $agora = true): array
{
    $e = $e->fresh();

    return app(SalvarCliente::class)->alterar($e->id, SalvarCliente::versao($e->id), [
        'codigo' => $e->codigo, 'codigo_dominio' => $e->codigo_dominio, 'razao_social' => $e->razao_social,
        'tipo_folha' => $tipo, 'analista_id' => (string) $e->analista_id,
        'inicio_competencia' => $e->inicio_competencia->format('Y-m'), 'ativo' => $e->ativo,
    ], $autor, true, $agora);
}

function atividadeTipo(Empresa $e, string $servico): Registro
{
    return Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $servico)->sole();
}

function etapasTipo(Registro $r): array
{
    return DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->orderBy('se.ordem')->pluck('re.concluida', 'se.descricao')->all();
}

it('"a partir da próxima competência" mantém as atividades abertas como estão', function () {
    $msgs = trocarTipo($this->alfa, 'prolabore', agora: false);

    expect(implode(' ', $msgs))->toContain('vale a partir da próxima competência')
        ->and(atividadeTipo($this->alfa, 'folha')->tipo_folha)->toBe('variavel')
        ->and(atividadeTipo($this->alfa, 'fgts')->status)->toBe('pendente');
});

it('"agora" aplica o novo tipo às atividades abertas: prazo, aplicabilidade e histórico', function () {
    DB::table('registros')->where('id', atividadeTipo($this->alfa, 'inss')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-20']);
    $prazoVariavel = atividadeTipo($this->alfa, 'folha')->prazo->format('Y-m-d');

    $msgs = trocarTipo($this->alfa, 'prolabore', agora: true);

    $folha = atividadeTipo($this->alfa, 'folha');
    $fgts = atividadeTipo($this->alfa, 'fgts');
    expect(implode(' ', $msgs))->toContain('Competência 11/2026: novo tipo de folha aplicado')
        ->toContain('passou(aram) a “não aplicável”')
        ->toContain('1 atividade(s) já concluída(s) mantêm o tipo anterior')
        ->not->toContain('vale a partir da próxima competência')
        // Pró-labore: folha no dia 30 da competência (variável: 3º dia útil do mês seguinte).
        ->and($folha->tipo_folha)->toBe('prolabore')
        ->and($folha->prazo->format('Y-m-d'))->toBe('2026-11-30')->not->toBe($prazoVariavel)
        ->and($fgts->status)->toBe('nao_aplicavel')
        ->and($fgts->prazo)->toBeNull()
        ->and(atividadeTipo($this->alfa, 'inss'))->tipo_folha->toBe('variavel')->status->toBe('concluida');

    $hist = Historico::query()->where('entidade', 'registro')->where('entidade_id', $fgts->id)->orderBy('id')->get();
    expect($hist->pluck('acao')->all())->toBe(['tipo_folha', 'status'])
        ->and($hist[1]->valor_novo)->toMatchArray(['status' => 'nao_aplicavel', 'motivo' => 'tipo de folha alterado no cadastro do cliente'])
        ->and($hist[1]->usuario_id)->toBe($this->gerente->id)
        ->and(Historico::query()->where('entidade', 'competencia')->where('acao', 'tipo_folha_empresa')->sole()->valor_novo)
        ->toMatchArray(['tipo_folha' => 'prolabore', 'empresa_id' => $this->alfa->id, 'concluidas_mantidas' => 1]);

    expect(Rotinas::descrever('tipo_folha', $hist[0]->valor_anterior, $hist[0]->valor_novo))
        ->toContain('Tipo de folha: Folha com variáveis → Pró-labore (cadastro do cliente)');
});

it('"agora": serviço que volta a se aplicar fica pendente com etapas; "não aplicável" da gerência continua', function () {
    $beta = Empresa::factory()->tipo('prolabore')->create(['codigo' => '202', 'analista_id' => $this->ana->id]);
    app(GeradorRegistros::class)->gerar($this->nov, [$beta->id]);
    DB::table('registros')->where('id', atividadeTipo($beta, 'dctf')->id)->update(['status' => 'nao_aplicavel', 'prazo' => null, 'prazo_base' => null]);
    expect(atividadeTipo($beta, 'fgts')->status)->toBe('nao_aplicavel');

    trocarTipo($beta, 'variavel', agora: true);

    $fgts = atividadeTipo($beta, 'fgts');
    expect($fgts->status)->toBe('pendente')
        ->and($fgts->prazo)->not->toBeNull()
        ->and(etapasTipo($fgts))->not->toBeEmpty()
        ->and(atividadeTipo($beta, 'dctf'))->status->toBe('nao_aplicavel')->tipo_folha->toBe('variavel');
});

it('"agora": as etapas passam a ser as do novo tipo e a marcação segue pela descrição', function () {
    $folha = atividadeTipo($this->alfa, 'folha');
    DB::table('registro_etapas as re')->where('re.registro_id', $folha->id)
        ->whereIn('re.etapa_id', DB::table('servico_etapas')->whereNull('tipo_folha')->where('servico_codigo', 'folha')
            ->whereIn('descricao', ['Informações recebidas', 'Lançado/importado na Domínio'])->pluck('id'))
        ->update(['concluida' => true, 'concluida_em' => now(), 'concluida_por' => $this->ana->id]);

    trocarTipo($this->alfa, 'domestica', agora: true);

    $etapas = etapasTipo($folha);
    expect(array_keys($etapas))->toContain('Folha lançada no eSocial Doméstico')->not->toContain('Lançado/importado na Domínio')
        ->and($etapas['Informações recebidas'])->toBeTrue()
        ->and(count($etapas))->toBe(8)
        ->and(Historico::query()->where('entidade', 'registro')->where('entidade_id', $folha->id)->where('acao', 'tipo_folha')->sole()->valor_novo)
        ->toMatchArray(['marcacoes_levadas' => ['Informações recebidas'], 'marcacoes_perdidas' => ['Lançado/importado na Domínio']]);
});

it('"agora": a entrega marcada passa para a entrega do novo tipo mesmo com outro nome; revisão interna continua', function () {
    $fgts = atividadeTipo($this->alfa, 'fgts');
    DB::table('registro_etapas')->where('registro_id', $fgts->id)
        ->update(['concluida' => true, 'concluida_em' => now(), 'concluida_por' => $this->ana->id]);
    DB::table('registros')->where('id', $fgts->id)
        ->update(['status' => 'revisao_interna', 'revisado_em' => now(), 'revisado_por_id' => $this->gerente->id]);

    trocarTipo($this->alfa, 'domestica', agora: true);

    $etapas = etapasTipo($fgts);
    expect($etapas)->toHaveKey('Enviado ao cliente')->not->toHaveKey('Enviada ao cliente')
        ->and($etapas['Enviado ao cliente'])->toBeTrue()
        ->and($fgts->fresh())->status->toBe('revisao_interna')->revisado_em->not->toBeNull();
});

it('"agora": revisão interna que fica sem a entrega marcada volta a em andamento e desmarca Revisado/Auditado', function () {
    $auditor = User::factory()->auditor()->create(['nome' => 'Auditora']);
    $fgts = atividadeTipo($this->alfa, 'fgts');
    // Entrega marcada só pela etapa geral; sem etapa equivalente no tipo novo, a marcação se perde.
    $entregaGeral = DB::table('servico_etapas')->where('servico_codigo', 'fgts')->whereNull('tipo_folha')->where('indica_entrega', true)->value('id');
    DB::table('registro_etapas')->where('registro_id', $fgts->id)->where('etapa_id', $entregaGeral)
        ->update(['concluida' => true, 'concluida_em' => now(), 'concluida_por' => $this->ana->id]);
    DB::table('servico_etapas')->where('servico_codigo', 'fgts')->where('tipo_folha', 'domestica')->where('indica_entrega', true)
        ->update(['indica_entrega' => false]);
    DB::table('registros')->where('id', $fgts->id)->update(['status' => 'revisao_interna',
        'revisado_em' => now(), 'revisado_por_id' => $this->gerente->id, 'auditado_em' => now(), 'auditado_por_id' => $auditor->id]);

    trocarTipo($this->alfa, 'domestica', agora: true);

    $hist = Historico::query()->where('entidade', 'registro')->where('entidade_id', $fgts->id)->where('acao', 'status')->sole();
    expect($fgts->fresh())->status->toBe('em_andamento')->revisado_em->toBeNull()->auditado_em->toBeNull()
        ->and($hist->valor_anterior)->toMatchArray(['status' => 'revisao_interna', 'revisado' => true, 'auditado' => true, 'auditado_por_id' => $auditor->id])
        ->and($hist->valor_novo)->toMatchArray(['status' => 'em_andamento', 'revisado' => false, 'auditado' => false]);
});

it('"agora": suspensa continua suspensa; aguardando documentação vira não aplicável; exceção da empresa vale', function () {
    DB::table('registros')->where('id', atividadeTipo($this->alfa, 'fgts')->id)->update(['status' => 'suspensa']);
    DB::table('registros')->where('id', atividadeTipo($this->alfa, 'd13a')->id)->update(['status' => 'aguardando_documentacao', 'pendencias' => 'x']);
    DB::table('empresa_servico_excecoes')->insert(['empresa_id' => $this->alfa->id, 'servico_codigo' => 'inss', 'motivo' => 'teste']);

    trocarTipo($this->alfa, 'prolabore', agora: true);

    expect(atividadeTipo($this->alfa, 'fgts'))->status->toBe('suspensa')->prazo->toBeNull()->tipo_folha->toBe('prolabore')
        ->and(atividadeTipo($this->alfa, 'd13a'))->status->toBe('nao_aplicavel')->prazo->toBeNull()
        ->and(atividadeTipo($this->alfa, 'inss'))->status->toBe('nao_aplicavel')->prazo->toBeNull();
});

it('"agora" altera todas as competências abertas, com mensagem e resumo por competência', function () {
    $this->travelTo('2026-11-26 10:00:00');
    $dez = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-11-26');

    $msgs = trocarTipo($this->alfa, 'fixa', agora: true);

    expect(implode(' ', $msgs))->toContain('Competência 11/2026: novo tipo')->toContain('Competência 12/2026: novo tipo')
        ->and(Registro::query()->where('empresa_id', $this->alfa->id)->where('tipo_folha', 'variavel')->count())->toBe(0)
        ->and(Historico::query()->where('entidade', 'competencia')->where('acao', 'tipo_folha_empresa')->pluck('entidade_id')->sort()->values()->all())
        ->toBe(collect([$this->nov->id, $dez->id])->sort()->values()->all());
});

it('"agora" limpa "Revisado" de atividade em revisão interna que deixa de se aplicar', function () {
    DB::table('registros')->where('id', atividadeTipo($this->alfa, 'fgts')->id)
        ->update(['status' => 'revisao_interna', 'revisado_em' => now(), 'revisado_por_id' => $this->gerente->id]);

    trocarTipo($this->alfa, 'prolabore', agora: true);

    expect(atividadeTipo($this->alfa, 'fgts'))->status->toBe('nao_aplicavel')->revisado_em->toBeNull();
});

it('tela: trocar o tipo com competência aberta abre o pop-up e só grava depois da escolha', function () {
    $tela = Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->call('abrir', $this->alfa->id)
        ->set('form.tipo_folha', 'prolabore')
        ->call('salvar')
        ->assertSet('perguntaTipo', ['11/2026'])
        ->assertSee('Quando a troca deve valer?');
    expect($this->alfa->fresh()->tipo_folha)->toBe('variavel');

    $tela->call('confirmarTipo', 'agora')
        ->assertSet('perguntaTipo', null)
        ->assertSee('novo tipo de folha aplicado');
    expect($this->alfa->fresh()->tipo_folha)->toBe('prolabore')
        ->and(atividadeTipo($this->alfa, 'folha')->tipo_folha)->toBe('prolabore');
});

it('tela: "a partir da próxima" grava o cadastro sem mexer nas rotinas; cancelar não grava', function () {
    $tela = Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->call('abrir', $this->alfa->id)
        ->set('form.tipo_folha', 'fixa')->call('salvar')
        ->call('cancelarTipo')->assertSet('perguntaTipo', null);
    expect($this->alfa->fresh()->tipo_folha)->toBe('variavel');

    $tela->call('salvar')->call('confirmarTipo', 'proxima')->assertSee('vale a partir da próxima competência');
    expect($this->alfa->fresh()->tipo_folha)->toBe('fixa')
        ->and(atividadeTipo($this->alfa, 'folha')->tipo_folha)->toBe('variavel');
});

it('tela: sem troca de tipo (ou sem competência aberta) não pergunta', function () {
    Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->call('abrir', $this->alfa->id)->set('form.grupo', 'GRUPO A')->call('salvar')
        ->assertSet('perguntaTipo', null)->assertSee('Cadastro atualizado.');

    $sem = Empresa::factory()->create(['codigo' => '303', 'inicio_competencia' => '2027-01-01']);
    Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->call('abrir', $sem->id)->set('form.tipo_folha', 'fixa')->call('salvar')
        ->assertSet('perguntaTipo', null)->assertSee('Cadastro atualizado.');
});

it('só a gerência responde ao pop-up', function () {
    Livewire::actingAs($this->ana)->test(Clientes::class)
        ->call('abrir', $this->alfa->id)->set('form.tipo_folha', 'prolabore')
        ->call('salvar')->assertForbidden();
    Livewire::actingAs($this->ana)->test(Clientes::class)
        ->call('abrir', $this->alfa->id)->call('confirmarTipo', 'agora')->assertForbidden();
    expect(fn () => trocarTipoComo($this->alfa, 'prolabore', $this->ana))->toThrow(AuthorizationException::class)
        ->and(atividadeTipo($this->alfa, 'folha')->tipo_folha)->toBe('variavel');
});

it('competência fechada nunca é alterada pela troca "agora"', function () {
    DB::table('competencias')->where('id', $this->nov->id)->update(['status' => 'fechada', 'fechada_em' => now(), 'fechada_por' => $this->gerente->id]);

    trocarTipo($this->alfa, 'prolabore', agora: true);

    expect(atividadeTipo($this->alfa, 'fgts')->status)->toBe('pendente')
        ->and(atividadeTipo($this->alfa, 'folha')->tipo_folha)->toBe('variavel');
});
