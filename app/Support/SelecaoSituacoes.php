<?php

namespace App\Support;

/**
 * Filtro de situação com várias escolhas (Rotinas e Solicitações, 30/11/2026).
 * Na URL é uma lista separada por vírgula (?situacao=em_atraso,revisao_interna); um valor só (links antigos)
 * continua valendo. Valores inválidos ou repetidos são descartados; a ordem segue a lista de válidas.
 */
final class SelecaoSituacoes
{
    /**
     * @param  list<string>  $validas
     * @return list<string>
     */
    public static function ler(?string $valor, array $validas): array
    {
        $escolhidas = array_map('trim', explode(',', (string) $valor));

        return array_values(array_filter($validas, fn ($v) => in_array($v, $escolhidas, true)));
    }

    /** @param  list<string>  $lista */
    public static function texto(array $lista): string
    {
        return implode(',', $lista);
    }

    /**
     * Acrescenta a situação se não estava escolhida, ou retira se estava. Situação inválida: nada muda.
     *
     * @param  list<string>  $validas
     */
    public static function alternar(?string $valor, string $situacao, array $validas): string
    {
        $lista = self::ler($valor, $validas);
        if (! in_array($situacao, $validas, true)) {
            return self::texto($lista);
        }
        $lista = in_array($situacao, $lista, true)
            ? array_values(array_diff($lista, [$situacao]))
            : self::ler(self::texto([...$lista, $situacao]), $validas);

        return self::texto($lista);
    }
}
