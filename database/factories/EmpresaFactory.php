<?php

namespace Database\Factories;

use App\Models\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Empresas fictícias para testes (sem CNPJ/CPF real).
 *
 * @extends Factory<Empresa>
 */
class EmpresaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'codigo' => (string) fake()->unique()->numberBetween(1, 99999),
            'codigo_dominio' => true,
            'razao_social' => mb_strtoupper(fake()->company()),
            'tipo_folha' => 'variavel',
            'inicio_competencia' => '2026-11-01',
            'ativo' => true,
        ];
    }

    public function tipo(string $tipoFolha): static
    {
        return $this->state(fn () => ['tipo_folha' => $tipoFolha] + ($tipoFolha === 'domestica'
            ? ['codigo' => 'D'.fake()->unique()->numberBetween(100, 999), 'codigo_dominio' => false]
            : []));
    }
}
