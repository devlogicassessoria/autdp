<?php

namespace App\Support;

/**
 * Campos de texto livre digitados na tela (pendências, observações, motivos).
 * LGPD (CLAUDE.md, regra 8): nada de senhas, logins de portais ou dados de saúde.
 */
final class TextoLivre
{
    public const TAMANHO_MAXIMO = 2000;

    /** "senha", "password", "login: x", "usuário: x", "user= x". */
    private const PADRAO_CREDENCIAL = '/senha|password|\b(login|usu[aá]rio|user)\s*[:=]/iu';

    /** Código da CID (ex. "CID F32", "CID-10 M54.5"): dado de saúde. */
    private const PADRAO_SAUDE = '/\bCID\b(\s*-?\s*10)?\s*[:\-]?\s*[A-Z]\d{2}/iu';

    /** Normaliza: apara espaços; vazio vira null. */
    public static function normalizar(?string $texto): ?string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? null : $texto;
    }

    /** Mensagem de erro, ou null se o texto pode ser gravado. */
    public static function problema(?string $texto, string $campo): ?string
    {
        if ($texto === null) {
            return null;
        }
        if (mb_strlen($texto) > self::TAMANHO_MAXIMO) {
            return "{$campo}: use no máximo ".self::TAMANHO_MAXIMO.' caracteres.';
        }
        if (preg_match(self::PADRAO_CREDENCIAL, $texto)) {
            return "{$campo}: não registre senhas nem logins de portais (LGPD).";
        }
        if (preg_match(self::PADRAO_SAUDE, $texto)) {
            return "{$campo}: não registre dados de saúde, como CID de atestado (LGPD). Afastamento guarda só tipo e datas.";
        }

        return null;
    }
}
