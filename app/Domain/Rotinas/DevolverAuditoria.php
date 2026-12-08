<?php

namespace App\Domain\Rotinas;

use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Models\Competencia;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use App\Support\TextoLivre;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Devolução pela auditoria (08/12/2026): revisão interna → em andamento, com motivo obrigatório (vai para o
 * histórico), limpando "Revisado" e "Auditado". Permissão: RegistroPolicy::auditar. Exige a versão lida (trava
 * otimista), como a edição: devolver muda o status.
 */
class DevolverAuditoria
{
    public function executar(int $registroId, ?string $versao, ?string $motivo, User $usuario, ?string $hoje = null): void
    {
        $hoje ??= now()->toDateString();

        DB::transaction(function () use ($registroId, $versao, $motivo, $usuario, $hoje) {
            $registro = Registro::query()->lockForUpdate()->findOrFail($registroId);
            $registro->setRelation('competencia', Competencia::query()->sharedLock()->findOrFail($registro->competencia_id));
            Gate::forUser($usuario)->authorize('auditar', $registro);

            if (AtualizarRegistro::versao($registroId) !== $versao) {
                throw new RotinaException('Esta atividade foi alterada por outra pessoa enquanto você editava. Reabra a atividade para ver a versão atual.');
            }
            if ($registro->status !== Situacao::REVISAO_INTERNA) {
                throw new RotinaException(Auditoria::MSG_DEVOLVER_FORA);
            }
            $motivo = TextoLivre::normalizar($motivo);
            if ($motivo === null) {
                throw new RotinaException(Auditoria::MSG_MOTIVO);
            }
            if (($problema = TextoLivre::problema($motivo, 'Motivo')) !== null) {
                throw new RotinaException($problema);
            }

            $campos = ['status' => 'em_andamento', 'revisado_em' => null, 'revisado_por_id' => null,
                'auditado_em' => null, 'auditado_por_id' => null];
            $anterior = ['status' => $registro->status];
            $novo = ['status' => 'em_andamento', 'motivo' => $motivo, 'devolvida_auditoria' => true];
            if ($registro->revisado_em !== null) {
                $anterior += ['revisado' => true, 'revisado_por_id' => $registro->revisado_por_id, 'revisado_em' => $registro->revisado_em->toIso8601String()];
                $novo['revisado'] = false;
            }
            if ($registro->auditado_em !== null) {
                $anterior += ['auditado' => true, 'auditado_por_id' => $registro->auditado_por_id, 'auditado_em' => $registro->auditado_em->toIso8601String()];
                $novo['auditado'] = false;
            }
            if ($registro->data_inicio === null) {
                $campos['data_inicio'] = $hoje;
                $novo['data_inicio'] = $hoje;
            }

            DB::table('registros')->where('id', $registro->id)->update($campos + [
                'atualizado_por' => $usuario->id,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            Historico::registrar('registro', $registro->id, 'status', $anterior, $novo, $usuario->id);
        });
    }
}
