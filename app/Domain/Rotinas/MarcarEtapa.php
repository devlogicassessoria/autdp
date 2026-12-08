<?php

namespace App\Domain\Rotinas;

use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Models\Competencia;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\Servico;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Marca ou desmarca uma etapa do checklist de uma atividade, com quem/quando e histórico.
 * Recebe o valor desejado (não "inverte"), para clique repetido ou tela desatualizada não desfazer o que outra pessoa fez.
 * Atividade concluída: só a gerência mexe nas etapas (desfazer conclusão também é só dela).
 * Folha em revisão interna sem "Revisado": a etapa de entrega não pode ser marcada (02/12/2026; a revisão vem antes do envio).
 * Folha de empresa com auditor: a etapa de entrega só com revisão, "Revisado" e "Auditado" (08/12/2026).
 */
class MarcarEtapa
{
    /**
     * @param  string|null  $lote  alteração em massa: identificador do lote, gravado no histórico
     * @return bool false quando a etapa já estava no estado pedido
     */
    public function executar(int $registroId, int $etapaId, bool $concluida, User $usuario, ?string $lote = null): bool
    {
        return DB::transaction(function () use ($registroId, $etapaId, $concluida, $usuario, $lote) {
            // Trava o registro: a conclusão confere a etapa de entrega sob a mesma trava.
            $registro = Registro::query()->lockForUpdate()->findOrFail($registroId);
            // Trava a competência antes da Policy (fechamento em andamento termina antes).
            $registro->setRelation('competencia', Competencia::query()->sharedLock()->findOrFail($registro->competencia_id));
            Gate::forUser($usuario)->authorize('update', $registro);

            if ($registro->status === 'nao_aplicavel') {
                throw new RotinaException('Atividade não aplicável: as etapas não se aplicam.');
            }

            if ($registro->status === 'concluida' && ! $usuario->isGerente()) {
                throw new RotinaException('Atividade concluída: só a gerência altera as etapas.');
            }

            $etapa = DB::table('registro_etapas as re')
                ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
                ->where('re.registro_id', $registroId)
                ->where('re.etapa_id', $etapaId)
                ->first(['re.concluida', 'se.descricao', 'se.indica_entrega']);
            if ($etapa === null) {
                throw new RotinaException('Etapa não encontrada nesta atividade.');
            }
            if ((bool) $etapa->concluida === $concluida) {
                return false;
            }
            if ($concluida && $etapa->indica_entrega && $registro->servico_codigo === Servico::FOLHA) {
                if ($registro->status === Situacao::REVISAO_INTERNA && $registro->revisado_em === null) {
                    throw new RotinaException("Marque “Revisado” antes de “{$etapa->descricao}”.");
                }
                if ($registro->status !== 'concluida' && Auditoria::auditorDaEmpresa($registro->empresa_id) !== null
                    && ($problema = Auditoria::problemaEntregaFolha($registro->status, $registro->revisado_em, $registro->auditado_em, $etapa->descricao)) !== null) {
                    throw new RotinaException($problema);
                }
            }

            DB::table('registro_etapas')
                ->where('registro_id', $registroId)->where('etapa_id', $etapaId)
                ->update([
                    'concluida' => $concluida,
                    'concluida_em' => $concluida ? now() : null,
                    'concluida_por' => $concluida ? $usuario->id : null,
                ]);

            Historico::registrar('registro', $registroId, 'etapa',
                ['etapa_id' => $etapaId, 'descricao' => $etapa->descricao, 'concluida' => (bool) $etapa->concluida],
                AtualizarRegistro::marcarLote(['etapa_id' => $etapaId, 'descricao' => $etapa->descricao, 'concluida' => $concluida], $lote),
                $usuario->id);

            return true;
        });
    }
}
