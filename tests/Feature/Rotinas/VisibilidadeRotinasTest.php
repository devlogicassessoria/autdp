<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\Visibilidade;
use App\Livewire\Painel;
use App\Livewire\Rotinas;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Visibilidade nas Rotinas (decisão de 30/11/2026, docs/regras-negocio.md §3): colaborador vê a atividade de que é
| responsável ou da empresa de que é o analista; gerente e visualizador veem tudo; sem responsável e sem analista: só gerência.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->visualizador = User::factory()->visualizador()->create(['nome' => 'Vera']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA', 'analista_id' => $this->bruno->id]);
    $this->gama = Empresa::factory()->create(['codigo' => '303', 'razao_social' => 'GAMA SEM ANALISTA LTDA', 'analista_id' => null]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function vAtividade(Empresa $empresa, string $servico): Registro
{
    return Registro::query()->where('empresa_id', $empresa->id)->where('servico_codigo', $servico)->sole();
}

function vTela(User $u, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($u)->test(Rotinas::class, ['competencia' => Competencia::sole()]);
}

function vPrimeiraEtapa(Registro $r): int
{
    return (int) DB::table('registro_etapas')->where('registro_id', $r->id)->orderBy('etapa_id')->value('etapa_id');
}

it('colaborador vê só as empresas de que é analista, com totais da carteira', function () {
    vTela($this->ana)
        ->assertSee('ALFA COMERCIO LTDA')
        ->assertDontSee('BETA SERVICOS LTDA')->assertDontSee('GAMA SEM ANALISTA LTDA')
        ->assertSee('1 empresa(s)')
        ->assertViewHas('totais', fn ($t) => $t['pendente'] === 6)
        ->assertViewHas('responsaveis', fn ($r) => $r->pluck('nome')->all() === ['Ana']);
});

it('colaborador vê a atividade de que é responsável em empresa de outro analista, e só ela', function () {
    $fgtsBeta = vAtividade($this->beta, 'fgts');
    DB::table('registros')->where('id', $fgtsBeta->id)->update(['responsavel_id' => $this->ana->id]);

    $t = vTela($this->ana)->assertSee('BETA SERVICOS LTDA')
        ->assertViewHas('totais', fn ($tt) => $tt['pendente'] === 7)
        ->assertViewHas('celulas', fn ($c) => $c->where('empresa_id', $this->beta->id)->pluck('servico_codigo')->all() === ['fgts']);

    $t->call('abrir', $fgtsBeta->id)->assertSet('registroId', $fgtsBeta->id)
        ->set('status', 'em_andamento')->call('salvar')->assertSet('mensagem', 'Alterações salvas.');
    expect($fgtsBeta->fresh()->status)->toBe('em_andamento');

    // Outra atividade da mesma empresa continua fora.
    vTela($this->ana)->call('abrir', vAtividade($this->beta, 'folha')->id)->assertForbidden();
});

it('fora da carteira: 403 ao abrir, pelo link direto, ao salvar e ao marcar etapa', function (string $empresa) {
    $r = vAtividade($this->{$empresa}, 'folha');

    vTela($this->ana)->call('abrir', $r->id)->assertForbidden()->assertSet('registroId', null);
    vTela($this->ana, ['atividade' => $r->id])->assertForbidden();
    $this->actingAs($this->ana)->get(route('rotinas', ['competencia' => $this->competencia->id, 'atividade' => $r->id]))->assertForbidden();

    expect(fn () => app(AtualizarRegistro::class)->executar($r->id, $this->ana, new AlteracaoRegistro(
        versao: AtualizarRegistro::versao($r->id), status: 'em_andamento')))->toThrow(AuthorizationException::class);
    expect(fn () => app(MarcarEtapa::class)->executar($r->id, vPrimeiraEtapa($r), true, $this->ana))->toThrow(AuthorizationException::class);

    expect($r->fresh()->status)->toBe('pendente');
    expect(DB::table('registro_etapas')->where('registro_id', $r->id)->where('concluida', true)->exists())->toBeFalse();
})->with(['de outro analista' => 'beta', 'sem responsável e sem analista' => 'gama']);

it('colaborador que perde a empresa não salva nem marca etapa na tela já aberta', function () {
    $r = vAtividade($this->alfa, 'folha');
    [$t1, $t2, $t3] = [vTela($this->ana)->call('abrir', $r->id), vTela($this->ana)->call('abrir', $r->id), vTela($this->ana)->call('abrir', $r->id)];

    DB::table('empresas')->where('id', $this->alfa->id)->update(['analista_id' => $this->bruno->id]);
    DB::table('registros')->where('empresa_id', $this->alfa->id)->update(['responsavel_id' => $this->bruno->id]);

    // Ação feita antes de a tela se redesenhar: o servidor recusa.
    $t1->call('salvar')->assertForbidden();
    $t2->call('marcarEtapa', vPrimeiraEtapa($r), true)->assertForbidden();
    // No próximo redesenho, o painel fecha sozinho.
    $t3->call('irParaPagina', 1)->assertSet('registroId', null)->assertDontSee('ALFA COMERCIO LTDA');
    vTela($this->ana)->call('abrir', $r->id)->assertForbidden();
    expect($r->fresh()->status)->toBe('pendente');
});

it('gerente e visualizador veem tudo, inclusive sem responsável e sem analista', function (string $quem) {
    $gama = vAtividade($this->gama, 'folha');
    vTela($this->{$quem})
        ->assertSee(['ALFA COMERCIO LTDA', 'BETA SERVICOS LTDA', 'GAMA SEM ANALISTA LTDA'])
        ->assertViewHas('totais', fn ($t) => $t['pendente'] === 18)
        ->call('abrir', $gama->id)->assertSet('registroId', $gama->id);
    vTela($this->{$quem}, ['atividade' => $gama->id])->assertSet('registroId', $gama->id);
})->with(['gerente', 'visualizador']);

it('a condição é a mesma no scope, na policy e na lista de ids', function () {
    $ids = Registro::query()->pluck('id');
    $daAna = Registro::query()->visiveisPara($this->ana)->pluck('id')->sort()->values()->all();

    expect($daAna)->toBe(Registro::query()->where('empresa_id', $this->alfa->id)->pluck('id')->sort()->values()->all())
        ->and(array_keys(Visibilidade::idsVisiveis($this->ana, $ids)))->toEqualCanonicalizing($daAna)
        ->and(count(Visibilidade::idsVisiveis($this->gerente, $ids)))->toBe(18)
        ->and(count(Visibilidade::idsVisiveis($this->visualizador, $ids)))->toBe(18);

    foreach (Registro::with('competencia')->get() as $r) {
        expect($this->ana->can('view', $r))->toBe(in_array($r->id, $daAna, true));
    }
});

it('painel mostra tudo, mas sem link para atividade fora da carteira', function () {
    $this->travelTo('2026-11-26 09:00:00');   // 13º 1ª parcela venceu em 25/11 para todas
    $alfa = vAtividade($this->alfa, 'd13a');
    $beta = vAtividade($this->beta, 'd13a');
    $linkAlfa = route('rotinas', ['competencia' => $this->competencia->id, 'atividade' => $alfa->id]);
    $linkBeta = route('rotinas', ['competencia' => $this->competencia->id, 'atividade' => $beta->id]);

    Livewire::actingAs($this->ana)->test(Painel::class, ['competencia' => $this->competencia])
        ->assertSee('BETA SERVICOS LTDA')
        ->assertSeeHtml('href="'.e($linkAlfa).'"')
        ->assertDontSeeHtml('href="'.e($linkBeta).'"')
        ->assertSee('fora da sua carteira');

    Livewire::actingAs($this->gerente)->test(Painel::class, ['competencia' => $this->competencia])
        ->assertSeeHtml('href="'.e($linkBeta).'"')
        ->assertDontSee('fora da sua carteira');
});
