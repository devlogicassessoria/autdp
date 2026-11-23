<?php

namespace Database\Seeders;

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

        User::create([
            'nome' => config('dp.gerente.nome'),
            'email' => $email,
            'papel' => User::PAPEL_GERENTE,
            'analista' => false,
            'ativo' => true,
            'password' => $senha,
        ]);
    }
}
