<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Livewire\Rotinas;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Filtros avançados e ordenação nas Rotinas (02/12/2026). Competência 11/2026, em 26/11/2026:
| ALFA (101, Ana, 5 func., grupo Sol): 13º 1ª parcela pendente e vencida (prazo 25/11).
| BETA (202, Bruno, 12 func.): 13º concluído em 25/11; FGTS em revisão interna, prazo 10/12, 1 etapa marcada.
| GAMA (303, sem analista): 13º concluído em 25/11; FGTS aguardando documentação, sem prazo.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id,
        'qtd_funcionarios' => 5, 'grupo' => 'Sol']);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA', 'analista_id' => $this->bruno->id,
        'qtd_funcionarios' => 12]);
    $this->gama = Empresa::factory()->create(['codigo' => '303', 'razao_social' => 'GAMA INDUSTRIA LTDA']);
    app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    $this->reg = fn (Empresa $e, string $s) => Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $s)->sole();
    $concluir = ['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-25'];
    DB::table('registros')->where('id', ($this->reg)($this->beta, 'd13a')->id)->update($concluir);
    DB::table('registros')->where('id', ($this->reg)($this->gama, 'd13a')->id)->update($concluir);
    DB::table('registros')->where('id', ($this->reg)($this->beta, 'fgts')->id)->update(['status' => 'revisao_interna', 'prazo' => '2026-12-10']);
    DB::table('registros')->where('id', ($this->reg)($this->gama, 'fgts')->id)
        ->update(['status' => 'aguardando_documentacao', 'pendencias' => 'Falta a relação de demitidos', 'prazo' => null]);
    $betaFgts = ($this->reg)($this->beta, 'fgts')->id;
    DB::table('registro_etapas')->where('registro_id', $betaFgts)
        ->where('etapa_id', DB::table('registro_etapas')->where('registro_id', $betaFgts)->min('etapa_id'))->update(['concluida' => true]);
    $this->travelTo('2026-11-26 09:00:00');
});

function telaRotinasFa(User $u, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($u)->test(Rotinas::class, ['competencia' => Competencia::sole()]);
}

function empresasRotinas($tela): array
{
    return $tela->viewData('empresas')->pluck('codigo')->all();
}

function condRot(string $c, string $o, array $v): array
{
    return ['c' => $c, 'o' => $o, 'v' => $v];
}

it('campos da empresa filtram a linha', function () {
    $cods = fn (array ...$c) => empresasRotinas(telaRotinasFa($this->gerente, ['f' => $c]));

    expect($cods(condRot('codigo', 'em', ['101;303'])))->toBe(['101', '303'])
        ->and($cods(condRot('razao_social', 'exceto', ['alfa comercio ltda'])))->toBe(['202', '303'])
        ->and($cods(condRot('grupo', 'igual', ['SOL'])))->toBe(['101'])
        ->and($cods(condRot('funcionarios', 'entre', ['6', ''])))->toBe(['202'])
        ->and($cods(condRot('analista', 'igual', ['_vazio'])))->toBe(['303'])
        ->and($cods(condRot('analista', 'exceto', [(string) $this->bruno->id])))->toBe(['101', '303']);
});

it('campos da atividade: com serviço escolhido valem para aquele serviço; sem ele, para alguma atividade (a mesma)', function () {
    $cods = fn (array $query) => empresasRotinas(telaRotinasFa($this->gerente, $query));

    expect($cods(['servico' => 'd13a', 'f' => [condRot('status', 'igual', ['concluida'])]]))->toBe(['202', '303'])
        ->and($cods(['servico' => 'fgts', 'f' => [condRot('status', 'igual', ['concluida'])]]))->toBe([])
        ->and($cods(['f' => [condRot('status', 'igual', ['revisao_interna'])]]))->toBe(['202'])
        ->and($cods(['f' => [condRot('situacao', 'em', ['em_atraso'])]]))->toBe(['101'])
        ->and($cods(['servico' => 'd13a', 'f' => [condRot('data_conclusao', 'entre', ['2026-11-25', ''])]]))->toBe(['202', '303'])
        ->and($cods(['f' => [condRot('servico', 'igual', ['fgts']), condRot('prazo', 'igual', ['10/12/2026'])]]))->toBe(['202'])
        ->and($cods(['f' => [condRot('etapas', 'entre', ['1', ''])]]))->toBe(['202'])
        ->and($cods(['f' => [condRot('responsavel', 'igual', ['_vazio']), condRot('status', 'igual', ['aguardando_documentacao'])]]))->toBe(['303'])
        // As condições da atividade valem para a MESMA atividade: prazo 25/11 e não concluída = só o 13º da ALFA.
        ->and($cods(['f' => [condRot('prazo', 'igual', ['2026-11-25']), condRot('status', 'exceto', ['concluida'])]]))->toBe(['101'])
        // E com campo da empresa.
        ->and($cods(['f' => [condRot('status', 'em', ['revisao_interna', 'aguardando_documentacao']), condRot('analista', 'igual', ['_vazio'])]]))->toBe(['303']);

    // Células que não atendem ficam esmaecidas (como o destaque dos filtros de célula).
    $celulas = telaRotinasFa($this->gerente, ['f' => [condRot('status', 'igual', ['revisao_interna'])]])->viewData('celulas');
    $beta = $this->beta->id;
    expect($celulas["{$beta}|fgts"]->destaque)->toBeTrue()
        ->and($celulas["{$beta}|folha"]->destaque)->toBeFalse();
});

it('colaborador: filtro avançado nunca amplia a carteira', function () {
    // Analista de outra carteira não é opção para ela: a condição é descartada e ela continua vendo só a dela.
    $t = telaRotinasFa($this->ana, ['f' => [condRot('analista', 'igual', [(string) $this->bruno->id])]])
        ->assertSet('f', [])->assertDontSee('BETA SERVICOS LTDA');
    expect(empresasRotinas($t))->toBe(['101']);
    telaRotinasFa($this->ana, ['f' => [condRot('codigo', 'em', ['202, 303'])]])->assertSee('Nenhuma empresa com esses filtros.');
    // Responsável de outra carteira não é opção para ela (descartado); continua vendo só a dela.
    $t = telaRotinasFa($this->ana, ['f' => [condRot('responsavel', 'igual', [(string) $this->bruno->id])]])->assertSet('f', []);
    expect(empresasRotinas($t))->toBe(['101']);
    $t->assertDontSeeHtml('<option value="'.$this->bruno->id.'">Bruno</option>');
    // Ordenar pelo prazo de um serviço também não traz empresa de fora.
    expect(empresasRotinas(telaRotinasFa($this->ana, ['ordem' => '-prazo_fgts'])))->toBe(['101']);
});

it('"marcar todas do filtro" da alteração em massa respeita os filtros avançados', function () {
    telaRotinasFa($this->gerente, ['f' => [condRot('codigo', 'igual', ['202'])]])
        ->call('iniciarMassa')->set('massaServico', 'fgts')->call('marcarTodasMassa')
        ->assertSet('massaSelecionadas', [(string) ($this->reg)($this->beta, 'fgts')->id]);

    telaRotinasFa($this->gerente)
        ->call('iniciarMassa')->set('massaServico', 'fgts')
        ->set('condicoes', [['k' => 1, 'c' => 'status', 'o' => 'igual', 'v' => ['aguardando_documentacao']]])->call('aplicarFiltros')
        ->call('marcarTodasMassa')
        ->assertSet('massaSelecionadas', [(string) ($this->reg)($this->gama, 'fgts')->id]);
});

it('ordenação pelas colunas da empresa e pelo prazo de um serviço (vazios por último)', function () {
    $cods = fn (string $ordem) => empresasRotinas(telaRotinasFa($this->gerente, ['ordem' => $ordem]));

    expect($cods('-codigo'))->toBe(['303', '202', '101'])
        ->and($cods('analista'))->toBe(['101', '202', '303'])
        ->and($cods('-analista'))->toBe(['202', '101', '303'])
        ->and($cods('prazo_fgts'))->toBe(['202', '101', '303'])
        ->and($cods('-prazo_fgts'))->toBe(['101', '202', '303'])
        ->and($cods(''))->toBe(['101', '202', '303']);

    telaRotinasFa($this->gerente)->call('irParaPagina', 2)
        ->call('ordenarPor', 'prazo_fgts')->assertSet('ordem', '-prazo_fgts')->assertSet('pagina', 1)
        ->assertSeeHtml('aria-sort="descending"')
        ->call('ordenarPor', 'prazo_fgts')->assertSet('ordem', 'prazo_fgts')
        ->call('ordenarPor', 'prazo_fgts')->assertSet('ordem', '')
        ->call('ordenarPor', 'prazo_inexistente')->assertSet('ordem', '');
});

it('URL de ida e volta e campos forjados descartados', function () {
    telaRotinasFa($this->gerente, ['f' => [condRot('servico', 'em', ['fgts', 'xyz']), condRot('prazo', 'entre', ['', '31/12/2026'])], 'ordem' => '-razao_social'])
        ->assertSet('f', [condRot('servico', 'em', ['fgts']), condRot('prazo', 'entre', ['', '2026-12-31'])])
        ->assertSet('ordem', '-razao_social')
        ->assertSee('Prazo até 31/12/2026');

    $t = telaRotinasFa($this->gerente, ['f' => [condRot('r.status', 'igual', ['x']), condRot('status', 'igual', ["concluida'--"]),
        condRot('etapas', 'entre', ['a', 'b'])], 'ordem' => '-e.id'])
        ->assertOk()->assertSet('f', [])->assertSet('ordem', '');
    expect(empresasRotinas($t))->toBe(['101', '202', '303']);
});

it('opções de analista: só de empresas com atividade que o usuário vê na competência', function () {
    $linha = [['k' => 1, 'c' => 'analista', 'o' => 'igual', 'v' => []]];
    telaRotinasFa($this->ana)->set('condicoes', $linha)
        ->assertSeeHtml('<option value="'.$this->ana->id.'">Ana</option>')
        ->assertDontSeeHtml('<option value="'.$this->bruno->id.'">Bruno</option>');
    telaRotinasFa($this->gerente)->set('condicoes', $linha)
        ->assertSeeHtml('<option value="'.$this->ana->id.'">Ana</option>')
        ->assertSeeHtml('<option value="'.$this->bruno->id.'">Bruno</option>');
});

it('colaborador: ordenar pelo prazo de um serviço põe no fim a empresa cuja atividade daquele serviço ele não vê', function () {
    // A Ana passa a ver a BETA pela folha (responsável), mas não o FGTS da BETA (prazo 10/12, antes do da ALFA, 14/12).
    DB::table('registros')->where('id', ($this->reg)($this->beta, 'folha')->id)->update(['responsavel_id' => $this->ana->id]);

    expect(empresasRotinas(telaRotinasFa($this->ana, ['ordem' => 'prazo_fgts'])))->toBe(['101', '202'])
        ->and(empresasRotinas(telaRotinasFa($this->ana, ['ordem' => '-prazo_fgts'])))->toBe(['101', '202'])
        // O gerente vê o FGTS da BETA: ela vem antes da ALFA no crescente.
        ->and(empresasRotinas(telaRotinasFa($this->gerente, ['ordem' => 'prazo_fgts'])))->toBe(['202', '101', '303']);
});

it('ordenação pelo tipo de folha da competência, só das atividades que o usuário vê', function () {
    // BETA: folha (vista pela Ana) variável; FGTS (só do Bruno) doméstica. GAMA: tudo fixa.
    DB::table('registros')->where('id', ($this->reg)($this->beta, 'folha')->id)->update(['responsavel_id' => $this->ana->id]);
    DB::table('registros')->where('id', ($this->reg)($this->beta, 'fgts')->id)->update(['tipo_folha' => 'domestica']);
    DB::table('registros')->where('empresa_id', $this->gama->id)->update(['tipo_folha' => 'fixa']);

    expect(empresasRotinas(telaRotinasFa($this->gerente, ['ordem' => 'tipo_folha'])))->toBe(['202', '303', '101'])
        ->and(empresasRotinas(telaRotinasFa($this->gerente, ['ordem' => '-tipo_folha'])))->toBe(['101', '303', '202'])
        // Para a Ana, a BETA conta só pela folha (variável): empata com a ALFA e o desempate é pelo id.
        ->and(empresasRotinas(telaRotinasFa($this->ana, ['ordem' => 'tipo_folha'])))->toBe(['101', '202']);
});

it('cabeçalho da empresa: vários botões, aria-sort "none" e o estado no aria-label do botão', function () {
    telaRotinasFa($this->gerente, ['ordem' => '-analista'])
        ->assertSeeHtml('<th aria-sort="none"><span class="ordenar-grupo">')
        ->assertSeeHtml('aria-label="Analista: ordenado de maior para menor; clique para ordenar de menor para maior"')
        ->assertSeeHtml('wire:click="ordenarPor(\'analista\')"');
});
