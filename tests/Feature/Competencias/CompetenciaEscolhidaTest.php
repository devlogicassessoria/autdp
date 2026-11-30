<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;

/*
| Bug: estando na competência 11, trocar de aba (Painel/Rotinas/Cronograma), clicar na logo ou entrar de novo pelo
| menu levava para a aberta mais recente (12). Agora os atalhos lembram a competência escolhida (sessão).
*/
beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-26 09:00:00');
    $this->gerente = User::factory()->gerente()->create();
    Empresa::factory()->create();
    $this->novembro = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-26');
    $this->dezembro = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-11-26');
});

it('sem competência escolhida, os atalhos levam à aberta mais recente', function () {
    $this->actingAs($this->gerente)->get('/rotinas')->assertRedirect(route('rotinas', $this->dezembro));
});

it('depois de abrir uma competência, as abas continuam nela', function (string $tela) {
    $this->actingAs($this->gerente)->get(route('rotinas', $this->novembro))->assertOk();

    $this->get("/{$tela}")->assertRedirect(route($tela, $this->novembro));
})->with(['rotinas', 'painel', 'cronograma']);

it('a escolha vale a partir de qualquer uma das três telas', function () {
    $this->actingAs($this->gerente)->get(route('cronograma', $this->novembro))->assertOk();
    $this->get('/rotinas')->assertRedirect(route('rotinas', $this->novembro));

    $this->get(route('painel', $this->dezembro))->assertOk();
    $this->get('/rotinas')->assertRedirect(route('rotinas', $this->dezembro));
});

it('competência escolhida que não existe mais cai na aberta mais recente', function () {
    $this->actingAs($this->gerente)->withSession(['competencia_escolhida' => 999999])
        ->get('/painel')->assertRedirect(route('painel', $this->dezembro));
});

it('o seletor de competência não deixa o navegador restaurar outra opção ao recarregar', function () {
    $this->actingAs($this->gerente)->get(route('rotinas', $this->novembro))
        ->assertSee('aria-label="Competência" autocomplete="off"', false);
});
