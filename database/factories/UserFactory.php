<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'nome' => mb_strtoupper(fake()->firstName()),
            'email' => fake()->unique()->safeEmail(),
            'papel' => User::PAPEL_COLABORADOR,
            'analista' => true,
            'ativo' => true,
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function gerente(): static
    {
        return $this->state(['papel' => User::PAPEL_GERENTE, 'analista' => false]);
    }

    public function visualizador(): static
    {
        return $this->state(['papel' => User::PAPEL_VISUALIZADOR, 'analista' => false]);
    }

    public function auditor(): static
    {
        return $this->state(['papel' => User::PAPEL_AUDITOR, 'analista' => false]);
    }

    public function inativo(): static
    {
        return $this->state(['ativo' => false]);
    }
}
