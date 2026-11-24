<?php

namespace App\Domain\Acessorias;

/**
 * Resumo de uma execução gravada em acessorias_sincronizacoes.
 */
final readonly class ResultadoSincronizacao
{
    public const CONCLUIDA = 'concluida';

    public const FALHOU = 'falhou';

    public function __construct(
        public int $id,
        /** concluida | falhou */
        public string $situacao,
        /** Empresas com consulta gravada (inclui as com erro). */
        public int $empresasConsultadas,
        /** Linhas gravadas em acessorias_entregas (GUIA DAE conta duas: fgts e inss). */
        public int $entregasLidas,
        /** Empresas cuja consulta terminou em erro. */
        public int $erros,
        /** Só texto técnico, sem dados de cliente nem token. */
        public ?string $mensagemErro = null,
    ) {}

    public function concluida(): bool
    {
        return $this->situacao === self::CONCLUIDA;
    }
}
