<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Livewire\Competencias;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Carteira\ImportadorCarteira;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create();
    Empresa::factory()->count(2)->create();
    Empresa::factory()->create(['revisar' => 'Empresa com folha sem analista']);
});

it('visitante vai para o login', function () {
    $this->get('/competencias')->assertRedirect('/login');
});

it('gerente abre a competência pela tela, vendo a prévia antes', function () {
    Livewire::actingAs($this->gerente)->test(Competencias::class)
        ->assertSee('Abrir competência 11/2026')
        ->call('prepararAbertura')
        ->assertSee('3')->assertSee('empresas entram')
        ->assertSee('Empresa com folha sem analista')
        ->assertSee('Confirmar abertura')
        ->call('abrir')
        ->assertSee('Competência 11/2026 aberta com 18 registros.')
        ->assertDontSee('Abrir competência 12/2026')
        ->assertSee('poderá ser aberta a partir de 24/11/2026');

    expect(Competencia::sole()->status)->toBe('aberta');
});

it('prévia mostra quem entrou e quem saiu em relação à anterior', function () {
    app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
    $sai = Empresa::factory()->create(['razao_social' => 'SAI EM NOVEMBRO', 'inicio_competencia' => '2026-11-01']);
    // empresa que só entrou depois da abertura de 11 e sai em 11: estava fora da anterior; outra sai
    $saiu = Empresa::query()->orderBy('id')->first();
    $saiu->update(['saida_competencia' => '2026-11-01']);
    Empresa::factory()->create(['razao_social' => 'ENTRA EM DEZEMBRO', 'inicio_competencia' => '2026-12-01']);

    Livewire::actingAs($this->gerente)->test(Competencias::class)
        ->call('prepararAbertura')
        ->assertSee('ENTRA EM DEZEMBRO')
        ->assertSee($saiu->razao_social);
});

it('fechar pela tela exige marcar "fechar mesmo assim" quando há pendências', function () {
    $c = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    Livewire::actingAs($this->gerente)->test(Competencias::class)
        ->call('prepararFechamento', $c->id)
        ->assertSee('atividade(s) não concluída(s)')
        ->call('fechar')
        ->assertSee('Confirme para fechar mesmo assim')
        ->set('confirmarNaoConcluidas', true)
        ->call('fechar')
        ->assertSee('Competência 11/2026 fechada');

    expect($c->fresh()->status)->toBe('fechada');
});

it('reabrir pela tela pede justificativa', function () {
    $c = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
    app(FecharCompetencia::class)->executar($c, $this->gerente, true);

    Livewire::actingAs($this->gerente)->test(Competencias::class)
        ->call('prepararReabertura', $c->id)
        ->call('reabrir')
        ->assertSee('Informe a justificativa')
        ->set('justificativa', 'Correção do INSS de uma empresa')
        ->call('reabrir')
        ->assertSee('Competência 11/2026 reaberta.');

    expect($c->fresh()->status)->toBe('aberta');
});

it('colaborador e visualizador veem a lista, mas não abrem nem fecham', function (string $papel) {
    $c = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
    $u = User::factory()->create(['papel' => $papel]);

    Livewire::actingAs($u)->test(Competencias::class)
        ->assertSee('11/2026')
        ->assertDontSee('Abrir competência')
        ->assertDontSee('Fechar</button>', false)
        ->call('prepararAbertura')->assertForbidden();

    Livewire::actingAs($u)->test(Competencias::class)->call('abrir')->assertForbidden();
    Livewire::actingAs($u)->test(Competencias::class)->call('prepararFechamento', $c->id)->assertForbidden();

    expect($c->fresh()->status)->toBe('aberta');
})->with(['colaborador', 'visualizador']);

it('página renderiza para usuário logado', function () {
    $this->actingAs($this->gerente)->get('/competencias')->assertOk()->assertSee('Competências');
});

it('confirmação abre a competência da prévia, nunca a seguinte', function () {
    $tela = Livewire::actingAs($this->gerente)->test(Competencias::class)->call('prepararAbertura');

    // Outra pessoa abre 11/2026 entre a prévia e a confirmação.
    app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
    $this->travelTo('2026-12-02 09:00:00');

    $tela->call('abrir')->assertSee('A competência 11/2026 já existe.');
    expect(Competencia::count())->toBe(1);
});

it('não deixa alterar a competência escolhida pelo navegador', function () {
    $c = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    Livewire::actingAs($this->gerente)->test(Competencias::class)->set('competenciaId', $c->id);
})->throws(CannotUpdateLockedPropertyException::class);

it('prévia mostra o bloqueio por empresa sem tipo de folha e desabilita a confirmação', function () {
    Empresa::factory()->tipo('sem_folha')->create(['razao_social' => 'SEM TIPO LTDA', 'revisar' => ImportadorCarteira::MOTIVO_TIPO_VAZIO]);

    Livewire::actingAs($this->gerente)->test(Competencias::class)
        ->call('prepararAbertura')
        ->assertSee('Abertura bloqueada')
        ->assertSee('SEM TIPO LTDA')
        ->assertSeeHtml('disabled>Confirmar abertura')
        ->call('abrir')
        ->assertSee('Corrija o tipo de folha antes de abrir');

    expect(Competencia::count())->toBe(0);
});
