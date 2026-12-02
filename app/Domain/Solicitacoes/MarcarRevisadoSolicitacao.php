<?php

namespace App\Domain\Solicitacoes;

use App\Domain\Revisao\Revisado;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marca ou desmarca "Revisado" numa solicitação em revisão interna (02/12/2026), com quem/quando e histórico.
 * Recebe o valor desejado (não "inverte"). Permissão: a mesma da edição (SolicitacaoPolicy::update).
 * Como MarcarEtapaSolicitacao, não mexe em updated_at (versão da trava otimista); AtualizarSolicitacao relê
 * revisado_em sob a trava ao concluir.
 */
class MarcarRevisadoSolicitacao
{
    /**
     * @return bool false quando já estava no estado pedido
     */
    public function executar(int $solicitacaoId, bool $revisado, User $usuario): bool
    {
        return DB::transaction(function () use ($solicitacaoId, $revisado, $usuario) {
            $s = Solicitacao::query()->lockForUpdate()->findOrFail($solicitacaoId);
            Gate::forUser($usuario)->authorize('update', $s);

            if (! Revisado::podeMarcar($s->status)) {
                throw new SolicitacaoException(Revisado::MSG_FORA_DA_REVISAO);
            }
            if (($s->revisado_em !== null) === $revisado) {
                return false;
            }

            $anterior = $s->revisado_em === null ? ['revisado' => false] : [
                'revisado' => true,
                'revisado_por_id' => $s->revisado_por_id,
                'revisado_em' => $s->revisado_em->toIso8601String(),
            ];

            DB::table('solicitacoes')->where('id', $s->id)->update([
                'revisado_em' => $revisado ? now() : null,
                'revisado_por_id' => $revisado ? $usuario->id : null,
            ]);
            Historico::registrar('solicitacao', $s->id, 'revisado', $anterior, ['revisado' => $revisado], $usuario->id);

            return true;
        });
    }
}
