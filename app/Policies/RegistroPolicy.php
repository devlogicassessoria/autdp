<?php

namespace App\Policies;

use App\Domain\Revisao\Auditoria;
use App\Domain\Rotinas\Visibilidade;
use App\Models\Competencia;
use App\Models\Registro;
use App\Models\User;

/**
 * Ver: usuário ativo que enxerga a atividade (colaborador só a da sua carteira — Visibilidade, decisão 30/11/2026).
 * Escrita: gerente ou colaborador ativo que vê a atividade, e só em competência aberta
 * (o banco também recusa, via trigger bloquear_competencia_fechada).
 * Auditar (marcar "Auditado" e devolver, 08/12/2026): gerência ou o auditor da empresa, que vê a atividade, em
 * competência aberta.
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

    public function auditar(User $user, Registro $registro): bool
    {
        return $registro->competencia->isAberta()
            && Auditoria::podeAuditar($user, Auditoria::auditorDaEmpresa($registro->empresa_id))
            && Visibilidade::podeVer($user, $registro);
    }

    /** Alteração em massa nas Rotinas: gerente ou colaborador, competência aberta. Cada atividade passa ainda por update. */
    public function alterarEmMassa(User $user, Competencia $competencia): bool
    {
        return $user->ativo && $user->podeEditar() && $competencia->isAberta();
    }
}
