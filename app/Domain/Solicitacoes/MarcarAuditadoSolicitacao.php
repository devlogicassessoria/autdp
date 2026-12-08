<?php

namespace App\Domain\Solicitacoes;

use App\Domain\Revisao\Auditoria;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marca ou desmarca "Auditado" numa solicitação em revisão interna com "Revisado" (08/12/2026), com quem/quando e
 * histórico. Permissão: SolicitacaoPolicy::auditar. Não mexe em updated_at (como o "Revisado").
 */
class MarcarAuditadoSolicitacao
{
    /**
     * @return bool false quando já estava no estado pedido
     */
    public function executar(int $solicitacaoId, bool $auditado, User $usuario): bool
    {
        return DB::transaction(function () use ($solicitacaoId, $auditado, $usuario) {
            $s = Solicitacao::query()->lockForUpdate()->findOrFail($solicitacaoId);
            Gate::forUser($usuario)->authorize('auditar', $s);

            if (! Auditoria::podeMarcar($s->status, $s->revisado_em)) {
                throw new SolicitacaoException(Auditoria::MSG_FORA_DA_REVISAO);
            }
            if (($s->auditado_em !== null) === $auditado) {
                return false;
            }

            $anterior = $s->auditado_em === null ? ['auditado' => false] : [
                'auditado' => true,
                'auditado_por_id' => $s->auditado_por_id,
                'auditado_em' => $s->auditado_em->toIso8601String(),
            ];

            DB::table('solicitacoes')->where('id', $s->id)->update([
                'auditado_em' => $auditado ? now() : null,
                'auditado_por_id' => $auditado ? $usuario->id : null,
            ]);
            Historico::registrar('solicitacao', $s->id, 'auditado', $anterior, ['auditado' => $auditado], $usuario->id);

            return true;
        });
    }
}
