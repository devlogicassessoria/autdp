<?php

namespace App\Domain\Competencias;

use App\Models\Competencia;

/**
 * Competência em que a pessoa está trabalhando (Painel, Rotinas, Cronograma).
 *
 * Fica na sessão: trocar de aba, clicar na logo, recarregar ou voltar pelo menu mantém a competência escolhida,
 * em vez de pular para a aberta mais recente. Sem escolha (ou se ela não existir mais): a aberta mais recente,
 * ou a última, se todas estiverem fechadas.
 */
final class CompetenciaEscolhida
{
    private const CHAVE = 'competencia_escolhida';

    public static function lembrar(Competencia $competencia): void
    {
        session()->put(self::CHAVE, $competencia->id);
    }

    public static function atual(): ?Competencia
    {
        $id = session()->get(self::CHAVE);
        $escolhida = is_int($id) ? Competencia::query()->find($id) : null;

        return $escolhida ?? Competencia::query()
            ->orderByRaw("status = 'aberta' DESC")
            ->orderByDesc('referencia')
            ->first();
    }
}
