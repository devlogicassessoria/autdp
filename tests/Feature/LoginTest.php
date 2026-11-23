<?php

use App\Models\User;

it('mostra a tela de login', function () {
    $this->get('/login')->assertOk()->assertSee('Entrar');
});

it('usuário ativo entra e vai para competências', function () {
    $u = User::factory()->create(['email' => 'ana@exemplo.test', 'password' => 'senha-correta-123']);

    $this->post('/login', ['email' => 'ana@exemplo.test', 'password' => 'senha-correta-123'])
        ->assertRedirect(route('competencias'));
    $this->assertAuthenticatedAs($u);
});

it('senha errada não entra', function () {
    User::factory()->create(['email' => 'ana@exemplo.test', 'password' => 'senha-correta-123']);

    $this->post('/login', ['email' => 'ana@exemplo.test', 'password' => 'errada'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('usuário inativo (ex. analista importado) não entra', function () {
    User::factory()->inativo()->create(['email' => 'ana@exemplo.test', 'password' => 'senha-correta-123']);

    $this->post('/login', ['email' => 'ana@exemplo.test', 'password' => 'senha-correta-123'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('usuário desativado depois do login perde a sessão', function () {
    $u = User::factory()->create();
    $this->actingAs($u);
    $u->update(['ativo' => false]);

    $this->get('/competencias')->assertRedirect('/login');
    $this->assertGuest();
});

it('bloqueia após muitas tentativas', function () {
    $this->freezeTime();
    User::factory()->create(['email' => 'ana@exemplo.test']);
    foreach (range(1, 5) as $_) {
        $this->post('/login', ['email' => 'ana@exemplo.test', 'password' => 'x']);
    }

    $this->post('/login', ['email' => 'ana@exemplo.test', 'password' => 'x'])
        ->assertSessionHasErrors(['email' => 'Muitas tentativas. Tente de novo em 60 segundos.']);
});

it('sair encerra a sessão', function () {
    $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect('/login');
    $this->assertGuest();
});
