<?php

namespace App\Support;

/**
 * Um campo do catálogo de filtros avançados de uma tela (whitelist no servidor).
 * A expressão SQL é escrita no código do servidor, nunca vem do navegador; valores entram sempre como parâmetro.
 */
final class CampoFiltro
{
    public const TEXTO = 'texto';

    public const NUMERO = 'numero';

    public const DATA = 'data';

    /** Mês (competência): gravado como o 1º dia do mês; na tela, mm/aaaa. */
    public const MES = 'mes';

    /** Lista fechada (enum, responsável, serviço…): opções valor => rótulo. */
    public const LISTA = 'lista';

    public const SIM_NAO = 'sim_nao';

    /**
     * @param  string  $sql  expressão SQL (confiável, do código)
     * @param  list<mixed>  $bindings  parâmetros da própria expressão (ex.: "hoje" da situação calculada)
     * @param  array<string, string>  $opcoes  lista: valor => rótulo
     * @param  string|null  $rotuloNulo  lista: rótulo da opção "vazio" (ex.: "Sem analista"); null = sem essa opção
     * @param  string|null  $escopo  grupo do campo (Rotinas: "empresa" ou "atividade")
     * @param  bool  $apenasDigitos  texto comparado só pelos dígitos (CNPJ/CPF)
     * @param  bool  $inteiro  lista cujos valores são inteiros (ids): compara a coluna direto, sem ::text
     * @param  bool  $naUrl  false = a condição não vai para a URL (dado pessoal, LGPD: CNPJ/CPF)
     */
    public function __construct(
        public readonly string $chave,
        public readonly string $rotulo,
        public readonly string $tipo,
        public readonly string $sql,
        public readonly array $bindings = [],
        public readonly array $opcoes = [],
        public readonly ?string $rotuloNulo = null,
        public readonly ?string $escopo = null,
        public readonly bool $apenasDigitos = false,
        public readonly bool $inteiro = false,
        public readonly bool $naUrl = true,
    ) {}

    public static function texto(string $chave, string $rotulo, string $sql, ?string $escopo = null, bool $apenasDigitos = false,
        bool $naUrl = true): self
    {
        return new self($chave, $rotulo, self::TEXTO, $sql, escopo: $escopo, apenasDigitos: $apenasDigitos, naUrl: $naUrl);
    }

    /** @param  list<mixed>  $bindings */
    public static function numero(string $chave, string $rotulo, string $sql, array $bindings = [], ?string $escopo = null): self
    {
        return new self($chave, $rotulo, self::NUMERO, $sql, $bindings, escopo: $escopo);
    }

    public static function data(string $chave, string $rotulo, string $sql, ?string $escopo = null): self
    {
        return new self($chave, $rotulo, self::DATA, $sql, escopo: $escopo);
    }

    public static function mes(string $chave, string $rotulo, string $sql, ?string $escopo = null): self
    {
        return new self($chave, $rotulo, self::MES, $sql, escopo: $escopo);
    }

    /**
     * @param  array<string|int, string>  $opcoes
     * @param  list<mixed>  $bindings
     */
    public static function lista(string $chave, string $rotulo, string $sql, array $opcoes, ?string $rotuloNulo = null,
        array $bindings = [], ?string $escopo = null, bool $inteiro = false): self
    {
        $texto = [];
        foreach ($opcoes as $valor => $r) {
            // Lista de inteiros: só opções que são de fato inteiros (o SQL compara com ?::bigint).
            if ($inteiro && ! preg_match('/^\d{1,18}$/', (string) $valor)) {
                continue;
            }
            $texto[(string) $valor] = (string) $r;
        }

        return new self($chave, $rotulo, self::LISTA, $sql, $bindings, $texto, $rotuloNulo, $escopo, inteiro: $inteiro);
    }

    /**
     * Lista de ids (analista, responsável): compara a coluna inteira com parâmetro inteiro.
     *
     * @param  array<int|string, string>  $opcoes  id => nome
     */
    public static function listaIds(string $chave, string $rotulo, string $sql, array $opcoes, ?string $rotuloNulo = null,
        ?string $escopo = null): self
    {
        return self::lista($chave, $rotulo, $sql, $opcoes, $rotuloNulo, escopo: $escopo, inteiro: true);
    }

    public static function simNao(string $chave, string $rotulo, string $sql, ?string $escopo = null): self
    {
        return new self($chave, $rotulo, self::SIM_NAO, $sql, escopo: $escopo);
    }

    /** @return list<string> operadores aceitos para o tipo do campo */
    public function operadores(): array
    {
        return match ($this->tipo) {
            self::NUMERO, self::DATA, self::MES => [FiltrosAvancados::IGUAL, FiltrosAvancados::EXCETO, FiltrosAvancados::ENTRE, FiltrosAvancados::EM],
            self::SIM_NAO => [FiltrosAvancados::IGUAL],
            default => [FiltrosAvancados::IGUAL, FiltrosAvancados::EXCETO, FiltrosAvancados::EM],
        };
    }

    /** Opções da lista, incluindo a de "vazio" quando existir. @return array<string, string> */
    public function opcoesComNulo(): array
    {
        return $this->rotuloNulo === null ? $this->opcoes : [FiltrosAvancados::NULO => $this->rotuloNulo] + $this->opcoes;
    }
}
