<?php

namespace App\Domain\Solicitacoes;

use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Devolução pela auditoria (08/12/2026): revisão interna → em andamento, com motivo obrigatório (vai para o
 * histórico — exceção ao histórico sem textos livres, como o motivo de suspensão), limpando "Revisado" e "Auditado".
 * Permissão: SolicitacaoPolicy::auditar. Exige a versão lida (trava otimista).
 */
class DevolverAuditoriaSolicitacao
{
    public function executar(int $id, ?string $versao, ?string $motivo, User $usuario): void
    {
        DB::transaction(function () use ($id, $versao, $motivo, $usuario) {
            $s = Solicitacao::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($usuario)->authorize('auditar', $s);

            if (AtualizarSolicitacao::versao($id) !== $versao) {
                throw new SolicitacaoException('Esta solicitação foi alterada por outra pessoa enquanto você editava. Reabra para ver a versão atual.');
            }
            if ($s->status !== Situacao::REVISAO_INTERNA) {
                throw new SolicitacaoException(Auditoria::MSG_DEVOLVER_FORA);
            }
            $motivo = Regras::texto($motivo, 'o motivo');
            if ($motivo === null) {
                throw new SolicitacaoException(Auditoria::MSG_MOTIVO);
            }

            $anterior = ['status' => $s->status];
            $novo = ['status' => 'em_andamento', 'motivo' => $motivo, 'devolvida_auditoria' => true];
            if ($s->revisado_em !== null) {
                $anterior += ['revisado' => true, 'revisado_por_id' => $s->revisado_por_id, 'revisado_em' => $s->revisado_em->toIso8601String()];
                $novo['revisado'] = false;
            }
            if ($s->auditado_em !== null) {
                $anterior += ['auditado' => true, 'auditado_por_id' => $s->auditado_por_id, 'auditado_em' => $s->auditado_em->toIso8601String()];
                $novo['auditado'] = false;
            }

            DB::table('solicitacoes')->where('id', $s->id)->update([
                'status' => 'em_andamento',
                'revisado_em' => null, 'revisado_por_id' => null,
                'auditado_em' => null, 'auditado_por_id' => null,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            Historico::registrar('solicitacao', $s->id, 'status', $anterior, $novo, $usuario->id);
        });
    }
}
