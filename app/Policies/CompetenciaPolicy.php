<?php

namespace App\Policies;

use App\Models\Competencia;
use App\Models\User;

/**
 * Abrir, fechar e reabrir competência: só gerente ativo (CLAUDE.md, Papéis).
 */
class CompetenciaPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->ativo;
    }

    public function abrir(User $user): bool
    {
        return $user->ativo && $user->isGerente();
    }

    public function fechar(User $user, Competencia $competencia): bool
    {
        return $user->ativo && $user->isGerente() && $competencia->isAberta();
    }

    public function reabrir(User $user, Competencia $competencia): bool
    {
        return $user->ativo && $user->isGerente() && ! $competencia->isAberta();
    }
}
