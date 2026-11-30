<?php

namespace App\Domain\Rotinas;

/**
 * Resultado de uma alteração em massa: cada atividade selecionada cai em exatamente uma lista.
 */
final class ResultadoEmMassa
{
    /** @var list<array{id: int, codigo: string, razao_social: string}> */
    public array $aplicadas = [];

    /** @var list<array{id: int, codigo: string, razao_social: string}> */
    public array $semAlteracao = [];

    /** @var list<array{id: int, codigo: string, razao_social: string, motivo: string}> */
    public array $recusadas = [];

    public function __construct(public readonly string $lote) {}

    /** @return array{lote: string, aplicadas: list<array<string, mixed>>, semAlteracao: list<array<string, mixed>>, recusadas: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['lote' => $this->lote, 'aplicadas' => $this->aplicadas, 'semAlteracao' => $this->semAlteracao, 'recusadas' => $this->recusadas];
    }
}
