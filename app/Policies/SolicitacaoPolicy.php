<?php

namespace App\Policies;

use App\Models\Solicitacao;
use App\Models\User;

/**
 * Solicitações: todos os ativos veem; gerente e colaborador criam e editam.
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
}
