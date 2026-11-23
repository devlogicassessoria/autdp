<?php

namespace App\Domain\Competencias;

use App\Models\Competencia;
use App\Models\Historico;
use App\Models\User;
use App\Services\Exportacao\ExportadorCompetencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Fecha a competência: congela status e aplicabilidade e gera o Excel de segurança.
 */
class FecharCompetencia
{
    public function __construct(private ExportadorCompetencia $exportador) {}

    /** Atividades não concluídas (tudo que não é concluída nem não aplicável). */
    public static function naoConcluidas(Competencia $competencia): int
    {
        return DB::table('dp.registros')
            ->where('competencia_id', $competencia->id)
            ->whereNotIn('status', ['concluida', 'nao_aplicavel'])
            ->count();
    }

    /**
     * @return string caminho do Excel no disco "local"
     */
    public function executar(Competencia $competencia, User $gerente, bool $confirmarNaoConcluidas = false): string
    {
        return DB::transaction(function () use ($competencia, $gerente, $confirmarNaoConcluidas) {
            $competencia = Competencia::query()->lockForUpdate()->findOrFail($competencia->id);

            if (! $competencia->isAberta()) {
                throw new CompetenciaException("A competência {$competencia->rotulo()} já está fechada.");
            }
            Gate::forUser($gerente)->authorize('fechar', $competencia);

            $naoConcluidas = self::naoConcluidas($competencia);
            if ($naoConcluidas > 0 && ! $confirmarNaoConcluidas) {
                throw new CompetenciaException("Há {$naoConcluidas} atividade(s) não concluída(s) na competência {$competencia->rotulo()}. Confirme para fechar mesmo assim.");
            }

            $competencia->update([
                'status' => Competencia::FECHADA,
                'fechada_em' => now(),
                'fechada_por' => $gerente->id,
            ]);

            // Dentro da transação: se a cópia de segurança falhar, a competência não fecha.
            $arquivo = $this->exportador->salvar($competencia, 'fechamento');
            // Se algo falhar daqui até o commit, não fica Excel de um fechamento que não aconteceu.
            DB::afterRollBack(fn () => Storage::disk('local')->delete($arquivo));

            Historico::registrar('competencia', $competencia->id, 'fechamento',
                ['status' => Competencia::ABERTA],
                ['status' => Competencia::FECHADA, 'nao_concluidas' => $naoConcluidas, 'copia_excel' => $arquivo],
                $gerente->id);

            return $arquivo;
        });
    }
}
