<?php

namespace App\Services\Acessorias;

use RuntimeException;

/**
 * Falha que impede qualquer consulta ao Acessórias (ex.: token ausente ou inválido).
 * A mensagem nunca traz o token nem dados de cliente.
 */
final class AcessoriasException extends RuntimeException
{
    public static function tokenAusente(): self
    {
        return new self('Token do Acessórias não configurado: preencha ACESSORIAS_TOKEN no .env do servidor (somente leitura).');
    }

    public static function tokenInvalido(int $status): self
    {
        return new self("O Acessórias recusou o token (HTTP {$status}): confira ACESSORIAS_TOKEN no .env do servidor.");
    }

    /** N consultas seguidas com erro: o lote para (as já gravadas permanecem). */
    public static function indisponivel(int $errosSeguidos): self
    {
        return new self("Acessórias indisponível: {$errosSeguidos} consultas seguidas com erro. Lote interrompido; as consultas já feitas foram mantidas.");
    }
}
