<?php

namespace App\Domain\Solicitacoes;

final readonly class NovaSolicitacao
{
    public function __construct(
        public string $tipo,
        public ?int $empresaId,
        public string $funcionarioNome,
        public string $canal,
        public string $recebidaEm,
        public bool $documentacaoCompleta = true,
        public ?string $documentacaoPendente = null,
        public ?string $titulo = null,
        public ?string $observacoes = null,
        /** null = padrão do cadastro (rescisão → responsável de rescisões; demais → analista da folha). */
        public ?int $responsavelId = null,
        /** Aviso do Onvio que originou a solicitação (integracao.onvio_solicitacoes). */
        public ?string $onvioId = null,
    ) {}
}
