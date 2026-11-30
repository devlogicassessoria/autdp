<?php

namespace App\Policies;

use App\Domain\Rotinas\Visibilidade;
use App\Models\Competencia;
use App\Models\Registro;
use App\Models\User;

/**
 * Ver: usuário ativo que enxerga a atividade (colaborador só a da sua carteira — Visibilidade, decisão 30/11/2026).
 * Escrita: gerente ou colaborador ativo que vê a atividade, e só em competência aberta
 * (o banco também recusa, via trigger bloquear_competencia_fechada).
 */
class RegistroPolicy
{
    public function view(User $user, Registro $registro): bool
    {
        return $user->ativo && Visibilidade::podeVer($user, $registro);
    }

    public function update(User $user, Registro $registro): bool
    {
        return $user->ativo && $user->podeEditar() && $registro->competencia->isAberta()
            && Visibilidade::podeVer($user, $registro);
    }

    /** Alteração em massa nas Rotinas: gerente ou colaborador, competência aberta. Cada atividade passa ainda por update. */
    public function alterarEmMassa(User $user, Competencia $competencia): bool
    {
        return $user->ativo && $user->podeEditar() && $competencia->isAberta();
    }
}
