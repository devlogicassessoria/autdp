<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Filtros avançados por condição (02/12/2026, docs/regras-negocio.md "Filtros avançados e ordenação").
 *
 * Cada condição = campo + operador + valores, combinadas com E. Na URL:
 *   f[0][c]=campo&f[0][o]=entre&f[0][v][]=2026-12-01&f[0][v][]=2026-12-31
 * O catálogo de campos (whitelist) é montado no servidor por tela; campo ou operador desconhecido, valor inválido
 * ou condição incompleta é descartado em silêncio (nunca erro 500). Valores sempre parametrizados.
 *
 * Operadores: igual · exceto (não está em; aceita lista; inclui os vazios) · entre (inclusivo; um lado vazio = aberto)
 * · em (lista). Texto compara sem diferença de maiúsculas/acentos/espaços nas pontas.
 */
final class FiltrosAvancados
{
    public const IGUAL = 'igual';

    public const EXCETO = 'exceto';

    public const ENTRE = 'entre';

    public const EM = 'em';

    public const ROTULOS_OPERADOR = [
        self::IGUAL => 'igual a',
        self::EXCETO => 'exceto',
        self::ENTRE => 'entre',
        self::EM => 'em (lista)',
    ];

    /** Opção "vazio" das listas (ex.: sem analista, sem responsável). */
    public const NULO = '_vazio';

    public const LIMITE_CONDICOES = 10;

    public const LIMITE_VALORES = 200;

    public const TAMANHO_VALOR = 200;

    private const ACENTOS = 'áàâãäéèêëíìîïóòôõöúùûüçñÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑ';

    private const SEM_ACENTOS = 'aaaaaeeeeiiiiooooouuuucnAAAAAEEEEIIIIOOOOOUUUUCN';

    /** @var array<string, CampoFiltro> */
    private array $campos = [];

    /** @param  iterable<CampoFiltro>  $campos */
    public function __construct(iterable $campos)
    {
        foreach ($campos as $campo) {
            $this->campos[$campo->chave] = $campo;
        }
    }

    /** @return array<string, CampoFiltro> */
    public function campos(): array
    {
        return $this->campos;
    }

    public function campo(?string $chave): ?CampoFiltro
    {
        return is_string($chave) ? ($this->campos[$chave] ?? null) : null;
    }

    // ---------------------------------------------------------------- leitura e validação

    /**
     * Lê as condições (da URL ou do formulário) e devolve só as válidas, normalizadas, no formato da URL.
     *
     * @return list<array{c: string, o: string, v: list<string>}>
     */
    public function ler(mixed $bruto): array
    {
        if (! is_array($bruto)) {
            return [];
        }
        $validas = [];
        foreach ($bruto as $item) {
            if (count($validas) >= self::LIMITE_CONDICOES) {
                break;
            }
            $condicao = is_array($item) ? $this->condicao($item) : null;
            if ($condicao !== null) {
                $validas[] = $condicao;
            }
        }

        return $validas;
    }

    /**
     * @param  array<mixed>  $item
     * @return array{c: string, o: string, v: list<string>}|null
     */
    public function condicao(array $item): ?array
    {
        $campo = $this->campo(is_string($item['c'] ?? null) ? $item['c'] : null);
        $operador = $item['o'] ?? null;
        if ($campo === null || ! is_string($operador) || ! in_array($operador, $campo->operadores(), true)) {
            return null;
        }
        $brutos = $item['v'] ?? [];
        $brutos = is_array($brutos) ? $brutos : [$brutos];
        $textos = [];
        foreach ($brutos as $v) {
            if (count($textos) > self::LIMITE_VALORES * 2) {
                break;
            }
            if (is_scalar($v) || $v === null) {
                $textos[] = trim((string) $v);
            }
        }

        $valores = match ($operador) {
            self::IGUAL => $this->igual($campo, $textos),
            self::ENTRE => $this->entre($campo, $textos),
            default => $this->lista($campo, $textos),
        };

        return $valores === null ? null : ['c' => $campo->chave, 'o' => $operador, 'v' => $valores];
    }

    /** @param  list<string>  $textos */
    private function igual(CampoFiltro $campo, array $textos): ?array
    {
        foreach ($textos as $t) {
            if ($t !== '') {
                $v = $this->valor($campo, $t);

                return $v === null ? null : [$v];
            }
        }

        return null;
    }

    /** @param  list<string>  $textos */
    private function entre(CampoFiltro $campo, array $textos): ?array
    {
        $de = ($textos[0] ?? '') === '' ? '' : $this->valor($campo, $textos[0]);
        $ate = ($textos[1] ?? '') === '' ? '' : $this->valor($campo, $textos[1]);
        if ($de === null || $ate === null || ($de === '' && $ate === '')) {
            return null;
        }
        // De/até trocados: inverte (o pedido é claro).
        if ($de !== '' && $ate !== '' && $this->maior($campo, $de, $ate)) {
            [$de, $ate] = [$ate, $de];
        }

        return [$de, $ate];
    }

    /** @param  list<string>  $textos */
    private function lista(CampoFiltro $campo, array $textos): ?array
    {
        $itens = [];
        foreach ($textos as $t) {
            // Lista fechada vem de caixas (um valor por item); o resto aceita "a, b; c". Número com ";" na lista:
            // a vírgula é decimal ("1,5; 2" = 1.5 e 2); sem ";", a vírgula separa ("1,5" = 1 e 5).
            $partes = match (true) {
                in_array($campo->tipo, [CampoFiltro::LISTA, CampoFiltro::SIM_NAO], true) => [$t],
                $campo->tipo === CampoFiltro::NUMERO && str_contains($t, ';') => explode(';', $t),
                default => preg_split('/[;,]/', $t),
            };
            foreach ($partes as $p) {
                $p = trim($p);
                if ($p === '' || ($v = $this->valor($campo, $p)) === null) {
                    continue;
                }
                $itens[$campo->tipo === CampoFiltro::TEXTO && ! $campo->apenasDigitos ? self::dobrar($v) : $v] ??= $v;
                if (count($itens) >= self::LIMITE_VALORES) {
                    break 2;
                }
            }
        }

        return $itens === [] ? null : array_values($itens);
    }

    /** Valor validado e normalizado para o tipo do campo; null = inválido. */
    private function valor(CampoFiltro $campo, string $t): ?string
    {
        if (mb_strlen($t) > self::TAMANHO_VALOR) {
            return null;
        }

        return match ($campo->tipo) {
            CampoFiltro::TEXTO => $campo->apenasDigitos
                ? (($d = preg_replace('/\D/', '', $t)) === '' ? null : $d)
                : (($s = preg_replace('/\s+/u', ' ', $t)) === '' ? null : $s),
            CampoFiltro::NUMERO => self::numero($t),
            CampoFiltro::DATA => self::data($t),
            CampoFiltro::MES => self::mes($t),
            CampoFiltro::LISTA => array_key_exists($t, $campo->opcoesComNulo()) ? $t : null,
            CampoFiltro::SIM_NAO => in_array($t, ['sim', 'nao'], true) ? $t : null,
            default => null,
        };
    }

    private function maior(CampoFiltro $campo, string $a, string $b): bool
    {
        return $campo->tipo === CampoFiltro::NUMERO ? (float) $a > (float) $b : $a > $b;
    }

    public static function numero(string $t): ?string
    {
        $t = str_replace(' ', '', $t);
        // "1.234,5" ou "1234,5" (vírgula decimal) e "1234.5".
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $t)) {
            $t = str_replace(['.', ','], ['', '.'], $t);
        } else {
            $t = str_replace(',', '.', $t);
        }
        if (! preg_match('/^-?\d{1,12}(\.\d{1,4})?$/', $t)) {
            return null;
        }

        return $t;
    }

    /** aaaa-mm-dd ou dd/mm/aaaa → aaaa-mm-dd. */
    public static function data(string $t): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m)) {
            [$a, $mes, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $t, $m)) {
            [$d, $mes, $a] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return $a >= 1900 && $a <= 2200 && checkdate($mes, $d, $a) ? sprintf('%04d-%02d-%02d', $a, $mes, $d) : null;
    }

    /** aaaa-mm, mm/aaaa ou uma data → aaaa-mm-01. */
    public static function mes(string $t): ?string
    {
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $t, $m)) {
            [$a, $mes] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{4})$/', $t, $m)) {
            [$mes, $a] = [(int) $m[1], (int) $m[2]];
        } elseif (($d = self::data($t)) !== null) {
            return substr($d, 0, 8).'01';
        } else {
            return null;
        }

        return $a >= 1900 && $a <= 2200 && $mes >= 1 && $mes <= 12 ? sprintf('%04d-%02d-01', $a, $mes) : null;
    }

    /** Mesma dobra do SQL (sem acento, minúsculas): só para não repetir item na lista. */
    private static function dobrar(string $v): string
    {
        return mb_strtolower(strtr($v, array_combine(mb_str_split(self::ACENTOS), mb_str_split(self::SEM_ACENTOS))));
    }

    // ---------------------------------------------------------------- SQL

    /**
     * Aplica as condições (já lidas por ler()) com E. $escopo: só os campos desse escopo (Rotinas: empresa/atividade).
     *
     * @template T of Builder|EloquentBuilder
     *
     * @param  T  $q
     * @param  list<array{c: string, o: string, v: list<string>}>  $condicoes
     * @return T
     */
    public function aplicar(Builder|EloquentBuilder $q, array $condicoes, ?string $escopo = null): Builder|EloquentBuilder
    {
        foreach ($condicoes as $condicao) {
            $campo = $this->campo($condicao['c']);
            if ($campo === null || ($escopo !== null && $campo->escopo !== $escopo)) {
                continue;
            }
            [$sql, $bindings] = $this->sql($campo, $condicao['o'], $condicao['v']);
            $q->whereRaw($sql, $bindings);
        }

        return $q;
    }

    /** @param  list<array{c: string, o: string, v: list<string>}>  $condicoes */
    public function temEscopo(array $condicoes, string $escopo): bool
    {
        foreach ($condicoes as $c) {
            if ($this->campo($c['c'])?->escopo === $escopo) {
                return true;
            }
        }

        return false;
    }

    /**
     * SQL de uma condição (válida). Cada uso da expressão do campo repete os bindings dela.
     *
     * @param  list<string>  $valores
     * @return array{0: string, 1: list<mixed>}
     */
    public function sql(CampoFiltro $campo, string $operador, array $valores): array
    {
        $bindings = [];
        $expr = function () use ($campo, &$bindings): string {
            array_push($bindings, ...$campo->bindings);

            return "({$campo->sql})";
        };
        $param = function (string $molde, string $valor) use (&$bindings): string {
            $bindings[] = $molde === '?::bigint' ? (int) $valor : $valor;

            return $molde;
        };
        $lista = fn (string $molde, ?array $itens = null) => implode(', ', array_map(fn ($v) => $param($molde, $v), $itens ?? $valores));

        switch ($campo->tipo) {
            case CampoFiltro::SIM_NAO:
                $sql = $expr().(($valores[0] ?? 'sim') === 'sim' ? ' IS TRUE' : ' IS NOT TRUE');
                break;

            case CampoFiltro::TEXTO:
                // Vazio (null) entra como '' e, por isso, aparece em "exceto".
                $norm = $campo->apenasDigitos
                    ? fn (string $e) => "coalesce({$e}, '')"
                    : fn (string $e) => "lower(translate(regexp_replace(btrim(coalesce({$e}, '')), '\\s+', ' ', 'g'), '".self::ACENTOS."', '".self::SEM_ACENTOS."'))";
                $molde = $campo->apenasDigitos ? '?' : $norm('?::text');
                $e = $norm($expr());
                $sql = match ($operador) {
                    self::IGUAL => "{$e} = ".$param($molde, $valores[0]),
                    self::EM => "{$e} IN (".$lista($molde).')',
                    default => "{$e} NOT IN (".$lista($molde).')',
                };
                break;

            case CampoFiltro::LISTA:
                $nulo = in_array(self::NULO, $valores, true);
                $valores = array_values(array_diff($valores, [self::NULO]));
                // Montado na ordem do texto SQL: os bindings seguem a mesma ordem. Ids: coluna inteira × ?::bigint.
                $em = $campo->inteiro
                    ? fn () => $expr().' IN ('.$lista('?::bigint', $valores).')'
                    : fn () => $expr().'::text IN ('.$lista('?', $valores).')';
                if ($operador === self::EXCETO) {
                    $sql = $nulo
                        ? $expr().' IS NOT NULL'.($valores !== [] ? ' AND NOT ('.$em().')' : '')
                        : $expr().' IS NULL OR NOT ('.$em().')';
                } else {
                    $partes = $valores !== [] ? [$em()] : [];
                    if ($nulo) {
                        $partes[] = $expr().' IS NULL';
                    }
                    $sql = implode(' OR ', $partes);
                }
                break;

            default: // número, data, mês
                $molde = $campo->tipo === CampoFiltro::NUMERO ? '?::numeric' : '?::date';
                $sql = match ($operador) {
                    self::IGUAL => $expr().' = '.$param($molde, $valores[0]),
                    self::EM => $expr().' IN ('.$lista($molde).')',
                    self::EXCETO => $expr().' IS NULL OR '.$expr().' NOT IN ('.$lista($molde).')',
                    default => implode(' AND ', array_filter([
                        $valores[0] !== '' ? $expr().' >= '.$param($molde, $valores[0]) : null,
                        ($valores[1] ?? '') !== '' ? $expr().' <= '.$param($molde, $valores[1]) : null,
                    ])),
                };
        }

        return ["({$sql})", $bindings];
    }

    // ---------------------------------------------------------------- tela

    /** Texto curto da condição, para o resumo do que está aplicado. @param  array{c: string, o: string, v: list<string>}  $condicao */
    public function descrever(array $condicao): string
    {
        $campo = $this->campo($condicao['c']);
        if ($campo === null) {
            return '';
        }
        $mostrar = fn (string $v) => $this->exibir($campo, $v);
        $v = $condicao['v'];

        return $campo->rotulo.' '.match ($condicao['o']) {
            self::IGUAL => '= '.$mostrar($v[0]),
            self::ENTRE => match (true) {
                $v[0] === '' => 'até '.$mostrar($v[1]),
                ($v[1] ?? '') === '' => 'a partir de '.$mostrar($v[0]),
                default => 'entre '.$mostrar($v[0]).' e '.$mostrar($v[1]),
            },
            self::EM => 'em '.implode(', ', array_map($mostrar, $v)),
            default => 'exceto '.implode(', ', array_map($mostrar, $v)),
        };
    }

    /** Valor para a tela (datas dd/mm/aaaa, mês mm/aaaa, rótulo da lista). */
    public function exibir(CampoFiltro $campo, string $v): string
    {
        return match ($campo->tipo) {
            CampoFiltro::DATA => preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/', '$3/$2/$1', $v),
            CampoFiltro::MES => preg_replace('/^(\d{4})-(\d{2})-\d{2}$/', '$2/$1', $v),
            CampoFiltro::LISTA => $campo->opcoesComNulo()[$v] ?? $v,
            CampoFiltro::SIM_NAO => $v === 'sim' ? 'sim' : 'não',
            default => $v,
        };
    }

    /**
     * Condições aplicadas → linhas do formulário (rascunho). Listas digitadas viram um texto "a; b"; datas de
     * igual/entre ficam no formato do campo de data/mês do navegador.
     *
     * @param  list<array{c: string, o: string, v: list<string>}>  $condicoes
     * @return list<array{k: int, c: string, o: string, v: list<string>}>
     */
    public function paraFormulario(array $condicoes, int &$proximaChave): array
    {
        $linhas = [];
        foreach ($condicoes as $c) {
            $campo = $this->campo($c['c']);
            if ($campo === null) {
                continue;
            }
            $v = $c['v'];
            if ($campo->tipo === CampoFiltro::MES && $c['o'] !== self::EM && $c['o'] !== self::EXCETO) {
                $v = array_map(fn ($x) => $x === '' ? '' : substr($x, 0, 7), $v);
            }
            if (in_array($c['o'], [self::EM, self::EXCETO], true) && ! in_array($campo->tipo, [CampoFiltro::LISTA, CampoFiltro::SIM_NAO], true)) {
                // Números com vírgula decimal (separados por ";", que é o que a leitura espera quando há ";").
                $exibir = $campo->tipo === CampoFiltro::NUMERO ? fn ($x) => str_replace('.', ',', $x) : fn ($x) => $this->exibir($campo, $x);
                $v = [implode('; ', array_map($exibir, $v))];
            }
            $linhas[] = ['k' => ++$proximaChave, 'c' => $c['c'], 'o' => $c['o'], 'v' => array_values($v)];
        }

        return $linhas;
    }

    /**
     * Formulário vindo do navegador: só a forma (lista de linhas com c, o, v de textos), até o limite.
     * O conteúdo é validado por ler() ao aplicar.
     *
     * @return list<array{k: int, c: string, o: string, v: list<string>}>
     */
    public static function sanearFormulario(mixed $linhas, int &$proximaChave): array
    {
        $saida = [];
        $vistas = [];
        foreach (is_array($linhas) ? $linhas : [] as $l) {
            if (! is_array($l) || count($saida) >= self::LIMITE_CONDICOES) {
                continue;
            }
            $k = $l['k'] ?? null;
            $k = is_int($k) || (is_string($k) && ctype_digit($k)) ? (int) $k : null;
            if ($k !== null && isset($vistas[$k])) {
                continue;   // chave repetida (só por adulteração): descarta a linha
            }
            if ($k === null || $k < 1) {
                $k = ++$proximaChave;
            }
            $vistas[$k] = true;
            $proximaChave = max($proximaChave, $k);
            $v = is_array($l['v'] ?? null) ? $l['v'] : [];
            $v = array_slice(array_values(array_map(fn ($x) => is_scalar($x) ? mb_substr((string) $x, 0, 4000) : '', $v)), 0, self::LIMITE_VALORES);
            $saida[] = [
                'k' => $k,
                'c' => is_string($l['c'] ?? null) ? $l['c'] : '',
                'o' => is_string($l['o'] ?? null) ? $l['o'] : '',
                'v' => $v,
            ];
        }

        return $saida;
    }
}
