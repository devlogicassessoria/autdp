<?php

namespace App\Domain\Acessorias;

use RuntimeException;

/**
 * A sincronização não pôde começar (ex.: já existe outra em andamento na competência).
 * Mensagem para a tela/terminal, sem dados de cliente.
 */
final class SincronizacaoException extends RuntimeException
{
    public static function emAndamento(string $competencia, ?string $iniciadaEm): self
    {
        $desde = $iniciadaEm === null ? '' : ' (iniciada em '.$iniciadaEm.')';

        return new self("Já existe uma atualização do Acessórias em andamento para a competência {$competencia}{$desde}. Aguarde terminar.");
    }
}
