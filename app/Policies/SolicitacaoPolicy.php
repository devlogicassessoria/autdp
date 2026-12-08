<?php

namespace App\Policies;

use App\Domain\Revisao\Auditoria;
use App\Models\Solicitacao;
use App\Models\User;

/**
 * Solicitações: todos os ativos veem; gerente e colaborador criam e editam.
 * Auditar (marcar "Auditado" e devolver, 08/12/2026): gerência ou o auditor da empresa.
 * Regras finas (responsável, desfazer conclusão, concluir sem etapa de entrega) ficam em App\Domain\Solicitacoes.
 */
class SolicitacaoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->ativo;
    }

    public function view(User $user, Solicitacao $solicitacao): bool
    {
        return $user->ativo;
    }

    public function create(User $user): bool
    {
        return $user->ativo && $user->podeEditar();
    }

    public function update(User $user, Solicitacao $solicitacao): bool
    {
        return $user->ativo && $user->podeEditar();
    }

    public function auditar(User $user, Solicitacao $solicitacao): bool
    {
        return Auditoria::podeAuditar($user, Auditoria::auditorDaEmpresa($solicitacao->empresa_id));
    }
}
