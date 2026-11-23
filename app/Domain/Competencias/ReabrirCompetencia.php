<?php

namespace App\Domain\Competencias;

use App\Models\Competencia;
use App\Models\Historico;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Reabre competência fechada (só gerente), com justificativa obrigatória no histórico.
 */
class ReabrirCompetencia
{
    public const JUSTIFICATIVA_MINIMA = 10;

    public function executar(Competencia $competencia, User $gerente, string $justificativa): Competencia
    {
        $justificativa = trim($justificativa);
        if (mb_strlen($justificativa) < self::JUSTIFICATIVA_MINIMA) {
            throw new CompetenciaException('Informe a justificativa da reabertura (mínimo '.self::JUSTIFICATIVA_MINIMA.' caracteres).');
        }

        return DB::transaction(function () use ($competencia, $gerente, $justificativa) {
            $competencia = Competencia::query()->lockForUpdate()->findOrFail($competencia->id);

            if ($competencia->isAberta()) {
                throw new CompetenciaException("A competência {$competencia->rotulo()} já está aberta.");
            }
            Gate::forUser($gerente)->authorize('reabrir', $competencia);

            $anterior = [
                'status' => Competencia::FECHADA,
                'fechada_em' => $competencia->fechada_em?->toIso8601String(),
                'fechada_por' => $competencia->fechada_por,
            ];

            $competencia->update(['status' => Competencia::ABERTA, 'fechada_em' => null, 'fechada_por' => null]);

            Historico::registrar('competencia', $competencia->id, 'reabertura', $anterior,
                ['status' => Competencia::ABERTA, 'justificativa' => $justificativa], $gerente->id);

            return $competencia;
        });
    }
}
