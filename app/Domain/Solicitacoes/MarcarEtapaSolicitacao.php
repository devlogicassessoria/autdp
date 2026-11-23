<?php

namespace App\Domain\Solicitacoes;

use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marca/desmarca uma etapa da solicitação (valor desejado, não "inverter"), com quem/quando e histórico.
 * Solicitação concluída: só a gerência mexe nas etapas.
 */
class MarcarEtapaSolicitacao
{
    public function executar(int $solicitacaoId, int $ordem, bool $concluida, User $usuario): bool
    {
        return DB::transaction(function () use ($solicitacaoId, $ordem, $concluida, $usuario) {
            // Mesma trava da conclusão (que confere a etapa de entrega).
            $s = Solicitacao::query()->lockForUpdate()->findOrFail($solicitacaoId);
            Gate::forUser($usuario)->authorize('update', $s);
            if ($s->status === 'concluida' && ! $usuario->isGerente()) {
                throw new SolicitacaoException('Solicitação concluída: só a gerência altera as etapas.');
            }

            $etapa = DB::table('dp.solicitacao_etapas')->where('solicitacao_id', $solicitacaoId)->where('ordem', $ordem)->first();
            if ($etapa === null) {
                throw new SolicitacaoException('Etapa não encontrada nesta solicitação.');
            }
            if ((bool) $etapa->concluida === $concluida) {
                return false;
            }

            DB::table('dp.solicitacao_etapas')->where('solicitacao_id', $solicitacaoId)->where('ordem', $ordem)->update([
                'concluida' => $concluida,
                'concluida_em' => $concluida ? now() : null,
                'concluida_por' => $concluida ? $usuario->id : null,
            ]);
            Historico::registrar('solicitacao', $solicitacaoId, 'etapa',
                ['ordem' => $ordem, 'descricao' => $etapa->descricao, 'concluida' => (bool) $etapa->concluida],
                ['ordem' => $ordem, 'descricao' => $etapa->descricao, 'concluida' => $concluida],
                $usuario->id);

            return true;
        });
    }
}
