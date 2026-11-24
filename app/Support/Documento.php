<?php

namespace App\Support;

/**
 * CNPJ/CPF das empresas: só dígitos no banco, com dígitos verificadores conferidos.
 * Usado pela importação da carteira e pelo cadastro de clientes.
 */
final class Documento
{
    /** Só dígitos, completando zeros à esquerda (planilhas costumam perdê-los); vazio vira null. */
    public static function normalizar(?string $valor): ?string
    {
        $d = preg_replace('/\D/', '', (string) $valor);
        if ($d === '') {
            return null;
        }

        return str_pad($d, strlen($d) <= 11 ? 11 : 14, '0', STR_PAD_LEFT);
    }

    public static function valido(string $doc): bool
    {
        if (! preg_match('/^(\d{11}|\d{14})$/', $doc) || preg_match('/^(\d)\1+$/', $doc)) {
            return false;
        }

        $digito = function (string $base, array $pesos): int {
            $soma = 0;
            foreach ($pesos as $i => $peso) {
                $soma += (int) $base[$i] * $peso;
            }
            $resto = $soma % 11;

            return $resto < 2 ? 0 : 11 - $resto;
        };

        if (strlen($doc) === 11) {
            return $doc[9] === (string) $digito($doc, range(10, 2)) && $doc[10] === (string) $digito($doc, range(11, 2));
        }

        return $doc[12] === (string) $digito($doc, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2])
            && $doc[13] === (string) $digito($doc, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
    }

    /** 00.000.000/0000-00 ou 000.000.000-00. */
    public static function formatar(?string $doc): string
    {
        return match (strlen((string) $doc)) {
            14 => preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $doc),
            11 => preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $doc),
            default => (string) $doc,
        };
    }
}
