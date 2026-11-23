<?php

namespace Database\Seeders;

use App\Models\Historico;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Cria o primeiro gerente a partir de DP_GERENTE_EMAIL e DP_GERENTE_SENHA do .env.
 */
class UsuarioGerenteSeeder extends Seeder
{
    public function run(): void
    {
        $email = trim((string) config('dp.gerente.email'));
        $senha = (string) config('dp.gerente.senha');

        if ($email === '' || $senha === '') {
            $this->command?->warn('DP_GERENTE_EMAIL/DP_GERENTE_SENHA vazios no .env — nenhum gerente criado.');

            return;
        }

        if (User::where('email', $email)->exists()) {
            $this->command?->info("Gerente {$email} já existe — senha não alterada.");

            return;
        }

        $u = User::create([
            'nome' => config('dp.gerente.nome'),
            'email' => $email,
            'papel' => User::PAPEL_GERENTE,
            'analista' => false,
            'ativo' => true,
            'password' => $senha,
            // A senha ficou no .env: troca obrigatória no primeiro acesso (depois, apague-a do .env).
            'deve_trocar_senha' => true,
        ]);
        Historico::registrar('usuario', $u->id, 'criacao', null,
            ['nome' => $u->nome, 'email' => $email, 'papel' => User::PAPEL_GERENTE, 'origem' => 'UsuarioGerenteSeeder']);
        $this->command?->warn('Gerente criado. A senha do .env vale só para o primeiro acesso: troque-a e apague DP_GERENTE_SENHA do .env.');
    }
}
