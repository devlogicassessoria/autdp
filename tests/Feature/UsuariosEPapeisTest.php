<?php

use App\Models\User;
use Database\Seeders\UsuarioGerenteSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;

it('cria o gerente a partir do .env', function () {
    config(['dp.gerente.email' => 'coordenacao@exemplo.test', 'dp.gerente.senha' => 'uma-senha-de-teste-longa']);

    $this->seed(UsuarioGerenteSeeder::class);

    $gerente = User::where('email', 'coordenacao@exemplo.test')->sole();
    expect($gerente->papel)->toBe('gerente')
        ->and($gerente->ativo)->toBeTrue()
        ->and(Hash::check('uma-senha-de-teste-longa', $gerente->password))->toBeTrue();
});

it('não cria gerente sem e-mail e senha no .env', function () {
    config(['dp.gerente.email' => null, 'dp.gerente.senha' => null]);

    $this->seed(UsuarioGerenteSeeder::class);

    expect(User::count())->toBe(0);
});

it('não troca a senha de gerente já existente', function () {
    $existente = User::factory()->gerente()->create(['email' => 'coordenacao@exemplo.test']);
    config(['dp.gerente.email' => 'coordenacao@exemplo.test', 'dp.gerente.senha' => 'outra-senha']);

    $this->seed(UsuarioGerenteSeeder::class);

    expect($existente->fresh()->password)->toBe($existente->password);
});

it('aplica as permissões por papel no servidor', function (string $papel, bool $ativo, bool $gerenciar, bool $editar, bool $visualizar) {
    $u = User::factory()->create(['papel' => $papel, 'ativo' => $ativo]);

    expect(Gate::forUser($u)->allows('gerenciar'))->toBe($gerenciar)
        ->and(Gate::forUser($u)->allows('editar'))->toBe($editar)
        ->and(Gate::forUser($u)->allows('visualizar'))->toBe($visualizar);
})->with([
    'gerente' => ['gerente', true, true, true, true],
    'colaborador' => ['colaborador', true, false, true, true],
    'visualizador' => ['visualizador', true, false, false, true],
    'colaborador inativo' => ['colaborador', false, false, false, false],
]);

it('usuário recém-criado já vem com os defaults do banco (ativo, colaborador)', function () {
    $u = User::create(['nome' => 'NOVO', 'email' => 'novo@exemplo.test', 'password' => 'x']);

    expect($u->ativo)->toBeTrue()
        ->and($u->papel)->toBe('colaborador')
        ->and(Gate::forUser($u)->allows('editar'))->toBeTrue();
});
