<?php

namespace App\Policies;

use App\Models\Registro;
use App\Models\User;

/**
 * Escrita em registro: gerente ou colaborador ativo, e só em competência aberta
 * (o banco também recusa, via trigger dp.bloquear_competencia_fechada).
 */
class RegistroPolicy
{
    public function view(User $user, Registro $registro): bool
    {
        return $user->ativo;
    }

    public function update(User $user, Registro $registro): bool
    {
        return $user->ativo && $user->podeEditar() && $registro->competencia->isAberta();
    }
}
