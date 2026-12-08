<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Rotinas\MarcarEtapa;
use App\Livewire\Rotinas;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA', 'analista_id' => $this->bruno->id]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function atividade(Empresa $empresa, string $servico): Registro
{
    return Registro::query()->where('empresa_id', $empresa->id)->where('servico_codigo', $servico)->sole();
}

function tela(User $u, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($u)->test(Rotinas::class, ['competencia' => Competencia::sole()]);
}

it('/rotinas leva à competência aberta mais recente', function () {
    $this->actingAs($this->ana)->get('/rotinas')->assertRedirect(route('rotinas', $this->competencia));
    $this->actingAs($this->ana)->get(route('rotinas', $this->competencia))
        ->assertOk()->assertSee('Rotinas da competência')->assertSee('ALFA COMERCIO LTDA');
});

it('sem competência, /rotinas vai para competências; visitante vai para o login', function () {
    $this->get('/rotinas')->assertRedirect('/login');
    DB::table('historico')->delete();
    DB::table('registro_etapas')->delete();
    DB::table('registros')->delete();
    DB::table('competencias')->delete();
    $this->actingAs($this->ana)->get('/rotinas')->assertRedirect(route('competencias'));
});

it('mostra o quadro empresa × serviço com totais', function () {
    tela($this->gerente)
        ->assertSee(['101', 'ALFA COMERCIO LTDA', '202', 'BETA SERVICOS LTDA'])
        ->assertSee(['Folha', 'FGTS', 'INSS', 'DCTFWeb', '13º 1ª', 'FGTS 13º 1ª'])
        ->assertSee('03/12')            // prazo da folha variável de 11/2026
        ->assertViewHas('totais', fn ($t) => $t['pendente'] === 12);
});

it('filtra por busca, responsável e situação "em atraso"', function () {
    tela($this->gerente, ['busca' => 'beta'])->assertSee('BETA SERVICOS LTDA')->assertDontSee('ALFA COMERCIO LTDA');
    tela($this->ana, ['responsavel' => 'eu'])->assertSee('ALFA COMERCIO LTDA')->assertDontSee('BETA SERVICOS LTDA');

    // 13º 1ª parcela vence 25/11; em 26/11 está em atraso, exceto se concluída.
    $this->travelTo('2026-11-26 09:00:00');
    DB::table('registros')->where('id', atividade($this->beta, 'd13a')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-25']);

    tela($this->gerente, ['situacao' => 'em_atraso'])
        ->assertSee('ALFA COMERCIO LTDA')->assertDontSee('BETA SERVICOS LTDA')
        ->assertViewHas('totais', fn ($t) => $t['em_atraso'] === 1 && $t['concluida'] === 1);
});

it('filtra "aguardando validação do cliente"', function () {
    $r = atividade($this->alfa, 'folha');
    $etapa = fn (string $d) => DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.descricao', $d)->value('re.etapa_id');
    app(MarcarEtapa::class)->executar($r->id, $etapa('Enviada para validação'), true, $this->ana);

    tela($this->ana, ['situacao' => 'aguardando_validacao'])
        ->assertSee('ALFA COMERCIO LTDA')->assertDontSee('BETA SERVICOS LTDA')
        ->assertViewHas('totais', fn ($t) => $t['aguardando_validacao'] === 1);

    app(MarcarEtapa::class)->executar($r->id, $etapa('Validada pelo cliente'), true, $this->ana);
    tela($this->ana, ['situacao' => 'aguardando_validacao'])->assertSee('Nenhuma empresa com esses filtros.');
});

it('analista abre a atividade, marca etapa e salva o status', function () {
    $r = atividade($this->alfa, 'folha');
    $etapa = DB::table('registro_etapas')->where('registro_id', $r->id)->orderBy('etapa_id')->value('etapa_id');

    tela($this->ana)
        ->call('abrir', $r->id)
        ->assertSee('Fechamento da folha')->assertSee('Informações recebidas')
        ->call('marcarEtapa', $etapa, true)
        ->set('status', 'aguardando_documentacao')
        ->call('salvar')
        ->assertSee('descreva em Pendências')
        ->set('pendencias', 'Faltam as faltas de novembro')
        ->call('salvar')
        ->assertSee('Alterações salvas.')
        ->assertSee('Status: Pendente → Aguardando documentação')
        ->assertSee('Etapa “Informações recebidas” marcada');

    expect($r->fresh())->status->toBe('aguardando_documentacao')->pendencias->toBe('Faltam as faltas de novembro');
});

it('analista não vê troca de responsável; gerente troca pela tela', function () {
    $r = atividade($this->alfa, 'fgts');
    tela($this->ana)->call('abrir', $r->id)->assertDontSeeHtml('id="responsavelId"');

    tela($this->gerente)->call('abrir', $r->id)
        ->assertSeeHtml('id="responsavelId"')
        ->set('responsavelId', (string) $this->bruno->id)
        ->call('salvar')
        ->assertSee('Responsável: Ana → Bruno');
    expect($r->fresh()->responsavel_id)->toBe($this->bruno->id);

    // Mesmo forjando a requisição, o analista não troca.
    tela($this->ana)->call('abrir', $r->id)->set('responsavelId', (string) $this->ana->id)->call('salvar')
        ->assertSee('Só a gerência troca o responsável');
    expect($r->fresh()->responsavel_id)->toBe($this->bruno->id);
});

it('gerente conclui sem a etapa de entrega pela tela com a segunda confirmação', function () {
    $r = atividade($this->alfa, 'dctf');
    tela($this->gerente)->call('abrir', $r->id)
        ->set('status', 'concluida')
        ->assertSee('Confirmo que a entrega/transmissão foi feita')
        ->assertSee('Concluir mesmo sem essa etapa')
        ->set('entregaConfirmada', true)
        ->call('salvar')
        ->assertSee('Confirme para concluir mesmo assim')
        ->set('semEtapaEntrega', true)
        ->call('salvar')
        ->assertSee('Alterações salvas.')
        ->assertSee('concluída sem a etapa “Transmitida”');

    expect($r->fresh())->status->toBe('concluida')->data_conclusao->format('Y-m-d')->toBe('2026-11-23');
});

it('analista vê atividade concluída travada', function () {
    $r = atividade($this->alfa, 'dctf');
    DB::table('registros')->where('id', $r->id)->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-20']);

    tela($this->ana)->call('abrir', $r->id)
        ->assertSeeHtml('id="status" wire:model.live="status" disabled')
        ->assertViewHas('painel', fn ($p) => $p['statusTravado'] && $p['etapasTravadas']);
});

it('visualizador vê, mas não salva nem marca etapa', function () {
    $v = User::factory()->visualizador()->create();
    $r = atividade($this->alfa, 'folha');
    $etapa = DB::table('registro_etapas')->where('registro_id', $r->id)->value('etapa_id');

    tela($v)->call('abrir', $r->id)->assertSee('Somente leitura')->assertDontSee('Salvar</button>', false);
    tela($v)->call('abrir', $r->id)->set('status', 'em_andamento')->call('salvar')->assertForbidden();
    tela($v)->call('abrir', $r->id)->call('marcarEtapa', $etapa, true)->assertForbidden();

    expect($r->fresh()->status)->toBe('pendente');
    expect(DB::table('registro_etapas')->where('registro_id', $r->id)->where('concluida', true)->count())->toBe(0);
});

it('competência fechada fica somente leitura na tela', function () {
    app(FecharCompetencia::class)->executar($this->competencia, $this->gerente, true);
    $r = atividade($this->alfa, 'folha');

    tela($this->gerente)->assertSee('fechada: somente leitura')
        ->call('abrir', $r->id)->assertSee('Somente leitura (competência fechada)')
        ->set('status', 'em_andamento')->call('salvar')->assertForbidden();
});

it('não abre atividade de outra competência pela URL desta', function () {
    $r = atividade($this->alfa, 'folha');
    $this->travelTo('2026-12-02 09:00:00');
    $dezembro = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-12-02');

    Livewire::actingAs($this->ana)->test(Rotinas::class, ['competencia' => $dezembro])->call('abrir', $r->id)
        ->assertNotFound()->assertSet('registroId', null);
});

it('não deixa o navegador trocar a atividade aberta', function () {
    $r = atividade($this->alfa, 'folha');
    tela($this->ana)->call('abrir', $r->id)->set('registroId', atividade($this->beta, 'folha')->id);
})->throws(CannotUpdateLockedPropertyException::class);

it('pagina de 30 em 30 empresas', function () {
    Empresa::factory()->count(31)->create();
    app(GeradorRegistros::class)->gerar($this->competencia);

    tela($this->gerente)->assertSee('33 empresa(s) · página 1 de 2')
        ->call('irParaPagina', 2)->assertSee('página 2 de 2');
});

it('filtro desconhecido na URL é ignorado, sem erro', function () {
    tela($this->ana, ['tipoFolha' => 'xyz', 'situacao' => 'qualquer', 'responsavel' => 'x;1', 'servico' => str_repeat('a', 50)])
        ->assertOk()->assertSee('ALFA COMERCIO LTDA')->assertSet('tipoFolha', '')->assertSet('situacao', '');
});

it('colaborador forjando a tela não marca "não aplicável" nem conclui sem a etapa de entrega', function () {
    $r = atividade($this->alfa, 'folha');
    tela($this->ana)->call('abrir', $r->id)->set('status', 'nao_aplicavel')->set('motivo', 'forjado')->call('salvar')
        ->assertSee('Só a gerência altera a aplicabilidade');
    tela($this->ana)->call('abrir', $r->id)->set('status', 'concluida')->set('entregaConfirmada', true)->set('semEtapaEntrega', true)
        ->call('salvar')->assertSee('Só a gerência conclui sem ela');
    expect($r->fresh()->status)->toBe('pendente');
});

// ---------------------------------------------------------------- estado da tela sem recarregar (F5)

it('marcar etapa: a caixa sai marcada, o quadro e o histórico atualizam e o que foi digitado não se perde', function () {
    $r = atividade($this->alfa, 'folha');
    $etapa = DB::table('registro_etapas')->where('registro_id', $r->id)->orderBy('etapa_id')->value('etapa_id');
    $total = DB::table('registro_etapas')->where('registro_id', $r->id)->count();

    $t = tela($this->ana)->call('abrir', $r->id)->set('pendencias', 'Digitado e ainda não salvo');
    $versao = $t->get('versao');
    $antes = caixaDeEtapa($t->html(), "marcarEtapa({$etapa},");
    expect($antes)->not->toBeNull()->and($antes['marcada'])->toBeFalse();

    $t->call('marcarEtapa', $etapa, true)
        ->assertSet('mensagem', 'Etapa marcada.')
        ->assertSet('erro', null)
        ->assertSet('pendencias', 'Digitado e ainda não salvo')
        ->assertSet('versao', $versao)
        ->assertSet('rodadaEtapas', 1)
        ->assertSee("1/{$total}")                                      // célula do quadro
        ->assertSee('Etapa “Informações recebidas” marcada');          // histórico do painel

    $depois = caixaDeEtapa($t->html(), "marcarEtapa({$etapa},");
    expect($depois['marcada'])->toBeTrue()
        ->and($depois['chave'])->not->toBe($antes['chave']);           // wire:key novo: o navegador troca a caixa

    // Desmarcar pela mesma tela, sem remontar.
    $t->call('marcarEtapa', $etapa, false)->assertSet('mensagem', 'Etapa desmarcada.')->assertSee("0/{$total}");
    expect(caixaDeEtapa($t->html(), "marcarEtapa({$etapa},")['marcada'])->toBeFalse();
});

it('etapa recusada: a caixa continua como está no banco, com a mensagem de erro', function () {
    $r = atividade($this->alfa, 'dctf');
    $etapa = DB::table('registro_etapas')->where('registro_id', $r->id)->orderBy('etapa_id')->value('etapa_id');
    $t = tela($this->ana)->call('abrir', $r->id);
    $antes = caixaDeEtapa($t->html(), "marcarEtapa({$etapa},");

    // Outra pessoa concluiu enquanto a tela estava aberta.
    DB::table('registros')->where('id', $r->id)->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-23']);

    $t->call('marcarEtapa', $etapa, true)
        ->assertSet('erro', 'Atividade concluída: só a gerência altera as etapas.')
        ->assertSet('mensagem', null);
    $depois = caixaDeEtapa($t->html(), "marcarEtapa({$etapa},");
    expect($depois['marcada'])->toBeFalse()
        ->and($depois['chave'])->not->toBe($antes['chave']);           // troca a caixa mesmo no erro: desfaz o clique
    expect(DB::table('registro_etapas')->where('registro_id', $r->id)->where('concluida', true)->count())->toBe(0);
});

it('salvar logo depois de marcar etapa não acusa conflito e atualiza quadro, totais e selo sem recarregar', function () {
    $r = atividade($this->alfa, 'folha');
    $etapa = DB::table('registro_etapas')->where('registro_id', $r->id)->orderBy('etapa_id')->value('etapa_id');

    $t = tela($this->ana)->call('abrir', $r->id)
        ->call('marcarEtapa', $etapa, true)
        ->set('status', 'em_andamento')
        ->call('salvar')
        ->assertSet('erro', null)
        ->assertSet('mensagem', 'Alterações salvas.')
        ->assertSet('statusOriginal', 'em_andamento')
        ->assertSet('versao', DB::table('registros')->where('id', $r->id)->value(DB::raw('updated_at::text')))
        // Totais da carteira da Ana (só a ALFA: 6 atividades).
        ->assertViewHas('totais', fn ($tt) => ($tt['em_andamento'] ?? 0) === 1 && $tt['pendente'] === 5)
        ->assertViewHas('painel', fn ($p) => $p['situacao'] === 'em_andamento')
        ->assertSeeHtml('<span class="selo s-em_andamento">Em andamento</span>')
        ->assertSee('Status: Pendente → Em andamento');

    // Segundo salvamento na mesma tela também passa (versão recarregada).
    $t->set('observacoes', 'Segunda alteração')->call('salvar')->assertSet('erro', null)->assertSet('mensagem', 'Alterações salvas.');
    expect($r->fresh()->observacoes)->toBe('Segunda alteração');
});

it('célula aberta fica marcada como selecionada no quadro', function () {
    $r = atividade($this->alfa, 'folha');
    $selecionadas = fn ($t) => preg_match_all('/wire:click="abrir\((\d+)\)"\s+class="celula[^"]*\bselecionada\b/', $t->html(), $m) ? $m[1] : [];

    $t = tela($this->ana);
    expect($selecionadas($t))->toBe([]);
    $t->call('abrir', $r->id);
    expect($selecionadas($t))->toBe([(string) $r->id]);
    $t->call('fecharPainel');
    expect($selecionadas($t))->toBe([]);
});
