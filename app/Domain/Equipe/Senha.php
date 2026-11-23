<?php

namespace App\Domain\Equipe;

use Illuminate\Validation\Rules\Password;

/**
 * Política de senha do Logic DP: mínimo 12 caracteres, com letras e números.
 * (Sem consulta a serviço externo de senhas vazadas: nenhum dado sai do sistema.)
 */
final class Senha
{
    public const MINIMO = 12;

    public static function regra(): Password
    {
        return Password::min(self::MINIMO)->letters()->numbers();
    }

    /** Senha provisória forte e legível (sem caracteres ambíguos). */
    public static function provisoria(): string
    {
        $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $s = '';
        for ($i = 0; $i < 16; $i++) {
            $s .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
        }

        // Garante letra e número (regra()).
        return $s.random_int(2, 9);
    }
}
