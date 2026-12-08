<?php

namespace App\Domain\Rotinas;

use App\Domain\Revisao\Auditoria;
use App\Models\Competencia;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marca ou desmarca "Auditado" numa atividade em revisão interna com "Revisado" (08/12/2026), com quem/quando e
 * histórico. Permissão: RegistroPolicy::auditar (gerência ou o auditor da empresa). Como MarcarRevisado, não mexe em
 * updated_at: o formulário aberto continua válido e AtualizarRegistro relê auditado_em sob a trava ao concluir.
 */
class MarcarAuditado
{
    /**
     * @return bool false quando já estava no estado pedido
     */
    public function executar(int $registroId, bool $auditado, User $usuario): bool
    {
        return DB::transaction(function () use ($registroId, $auditado, $usuario) {
            $registro = Registro::query()->lockForUpdate()->findOrFail($registroId);
            $registro->setRelation('competencia', Competencia::query()->sharedLock()->findOrFail($registro->competencia_id));
            Gate::forUser($usuario)->authorize('auditar', $registro);

            if (! Auditoria::podeMarcar($registro->status, $registro->revisado_em)) {
                throw new RotinaException(Auditoria::MSG_FORA_DA_REVISAO);
            }
            if (($registro->auditado_em !== null) === $auditado) {
                return false;
            }

            $anterior = $registro->auditado_em === null ? ['auditado' => false] : [
                'auditado' => true,
                'auditado_por_id' => $registro->auditado_por_id,
                'auditado_em' => $registro->auditado_em->toIso8601String(),
            ];

            DB::table('registros')->where('id', $registro->id)->update([
                'auditado_em' => $auditado ? now() : null,
                'auditado_por_id' => $auditado ? $usuario->id : null,
            ]);
            Historico::registrar('registro', $registro->id, 'auditado', $anterior, ['auditado' => $auditado], $usuario->id);

            return true;
        });
    }
}
