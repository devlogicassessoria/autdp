<?php

namespace App\Services\Acessorias;

/**
 * Resultado da consulta de uma empresa × competência no Acessórias.
 * - ok: há entregas da competência;
 * - sem_dados: a API não tem entregas da competência para o documento (não é erro);
 * - erro: a consulta não pôde ser concluída (mensagem técnica, sem dados de cliente nem token).
 */
final readonly class ResultadoConsulta
{
    public const OK = 'ok';

    public const SEM_DADOS = 'sem_dados';

    public const ERRO = 'erro';

    /** @param list<EntregaAcessorias> $entregas */
    private function __construct(
        public string $resultado,
        public array $entregas,
        public ?string $mensagemErro,
    ) {}

    /** @param list<EntregaAcessorias> $entregas */
    public static function comEntregas(array $entregas): self
    {
        return $entregas === [] ? self::semDados() : new self(self::OK, array_values($entregas), null);
    }

    public static function semDados(): self
    {
        return new self(self::SEM_DADOS, [], null);
    }

    public static function erro(string $mensagem): self
    {
        return new self(self::ERRO, [], $mensagem);
    }

    public function ok(): bool
    {
        return $this->resultado === self::OK;
    }
}
