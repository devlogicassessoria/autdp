<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Ordenação pelas colunas das listas (02/12/2026). Na URL: ?ordem=-prazo (maior→menor) ou ?ordem=prazo (menor→maior);
 * sem "ordem" = ordem padrão da tela. Clicar no título alterna: maior→menor, menor→maior, padrão.
 * Colunas numa whitelist no servidor (expressão SQL do código); valor desconhecido = ordem padrão.
 * Vazios (NULL) sempre por último; desempate estável pelas colunas informadas (id/código).
 */
final class Ordenacao
{
    /** @var array<string, array{sql: string, bindings: list<mixed>}> */
    private array $colunas = [];

    /**
     * @param  array<string, string|array{0: string, 1: list<mixed>}>  $colunas  chave => expressão SQL ou [expressão, bindings]
     * @param  list<string>  $desempate  colunas para desempate (ex.: ['e.id'])
     */
    public function __construct(array $colunas, private readonly array $desempate = [])
    {
        foreach ($colunas as $chave => $sql) {
            $this->colunas[(string) $chave] = is_array($sql) ? ['sql' => $sql[0], 'bindings' => $sql[1]] : ['sql' => $sql, 'bindings' => []];
        }
    }

    /** @return array{coluna: string, desc: bool}|null */
    public function ler(?string $valor): ?array
    {
        $valor = trim((string) $valor);
        $desc = str_starts_with($valor, '-');

        $coluna = $desc ? substr($valor, 1) : $valor;

        return $coluna !== '' && isset($this->colunas[$coluna])
            ? ['coluna' => $coluna, 'desc' => $desc]
            : null;
    }

    /** Valor válido para a URL ('' = padrão). */
    public function sanear(?string $valor): string
    {
        $o = $this->ler($valor);

        return $o === null ? '' : ($o['desc'] ? '-' : '').$o['coluna'];
    }

    /** Próximo estado ao clicar na coluna: maior→menor, menor→maior, padrão. Coluna desconhecida: nada muda. */
    public function proxima(?string $atual, string $coluna): string
    {
        if (! isset($this->colunas[$coluna])) {
            return $this->sanear($atual);
        }
        $o = $this->ler($atual);
        if ($o === null || $o['coluna'] !== $coluna) {
            return '-'.$coluna;
        }

        return $o['desc'] ? $coluna : '';
    }

    /**
     * Aplica a ordem escolhida (NULLS LAST, desempate) ou, sem escolha válida, a padrão.
     *
     * @template T of Builder|EloquentBuilder
     *
     * @param  T  $q
     * @param  callable(T): mixed  $padrao
     * @return T
     */
    public function aplicar(Builder|EloquentBuilder $q, ?string $valor, callable $padrao): Builder|EloquentBuilder
    {
        $o = $this->ler($valor);
        if ($o === null) {
            $padrao($q);

            return $q;
        }
        $c = $this->colunas[$o['coluna']];
        $q->orderByRaw("({$c['sql']}) ".($o['desc'] ? 'DESC' : 'ASC').' NULLS LAST', $c['bindings']);
        foreach ($this->desempate as $coluna) {
            $q->orderBy($coluna, $o['desc'] ? 'desc' : 'asc');
        }

        return $q;
    }

    /** aria-sort do cabeçalho. */
    public function ariaSort(?string $valor, string $coluna): string
    {
        $o = $this->ler($valor);

        return $o === null || $o['coluna'] !== $coluna ? 'none' : ($o['desc'] ? 'descending' : 'ascending');
    }

    /**
     * Expressão para ordenar uma lista fechada pelo rótulo da tela (ex.: tipo de folha, status), não pelo código.
     *
     * @param  array<string, string>  $rotulos  valor => rótulo
     * @return array{0: string, 1: list<string>}
     */
    public static function porRotulo(string $expr, array $rotulos): array
    {
        $ordenados = $rotulos;
        uasort($ordenados, fn ($a, $b) => strcmp(self::chaveRotulo($a), self::chaveRotulo($b)));
        $casos = '';
        $bindings = [];
        $i = 0;
        foreach (array_keys($ordenados) as $valor) {
            $casos .= ' WHEN ? THEN '.(++$i);
            $bindings[] = (string) $valor;
        }

        return ["CASE ({$expr})::text{$casos} END", $bindings];
    }

    private static function chaveRotulo(string $r): string
    {
        return mb_strtolower(strtr($r, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ç' => 'C']));
    }
}
