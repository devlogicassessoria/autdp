<?php

namespace App\Domain\Rotinas;

use App\Domain\Revisao\Revisado;
use App\Models\Competencia;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marca ou desmarca "Revisado" numa atividade em revisão interna (02/12/2026), com quem/quando e histórico.
 * Recebe o valor desejado (não "inverte"). Permissão: a mesma da edição (RegistroPolicy::update), sem restrição
 * de "outra pessoa". Só com o status gravado em revisão interna.
 * Como MarcarEtapa, não mexe em updated_at (a versão da trava otimista): o formulário aberto continua válido, e
 * AtualizarRegistro relê revisado_em sob a trava ao concluir.
 */
class MarcarRevisado
{
    /**
     * @return bool false quando já estava no estado pedido
     */
    public function executar(int $registroId, bool $revisado, User $usuario): bool
    {
        return DB::transaction(function () use ($registroId, $revisado, $usuario) {
            $registro = Registro::query()->lockForUpdate()->findOrFail($registroId);
            // Trava a competência antes da Policy (fechamento em andamento termina antes).
            $registro->setRelation('competencia', Competencia::query()->sharedLock()->findOrFail($registro->competencia_id));
            Gate::forUser($usuario)->authorize('update', $registro);

            if (! Revisado::podeMarcar($registro->status)) {
                throw new RotinaException(Revisado::MSG_FORA_DA_REVISAO);
            }
            if (($registro->revisado_em !== null) === $revisado) {
                return false;
            }

            $anterior = $registro->revisado_em === null ? ['revisado' => false] : [
                'revisado' => true,
                'revisado_por_id' => $registro->revisado_por_id,
                'revisado_em' => $registro->revisado_em->toIso8601String(),
            ];

            DB::table('registros')->where('id', $registro->id)->update([
                'revisado_em' => $revisado ? now() : null,
                'revisado_por_id' => $revisado ? $usuario->id : null,
            ]);
            Historico::registrar('registro', $registro->id, 'revisado', $anterior, ['revisado' => $revisado], $usuario->id);

            return true;
        });
    }
}
