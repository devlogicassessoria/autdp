<?php

namespace App\Domain\Solicitacoes;

/**
 * Estado completo do formulário de edição; AtualizarSolicitacao grava (e audita) só o que mudou.
 */
final readonly class AlteracaoSolicitacao
{
    public function __construct(
        public string $versao,
        public string $status,
        public string $funcionarioNome,
        public string $canal,
        public ?string $titulo = null,
        public ?string $observacoes = null,
        public ?string $documentacaoPendente = null,
        /** Data em que a documentação ficou completa (só para quem recebeu incompleta). */
        public ?string $documentacaoCompletaEm = null,
        public ?int $responsavelId = null,
        public ?int $empresaId = null,
        public ?string $recebidaEm = null,
        public ?string $dataConclusao = null,
        public bool $entregaConfirmada = false,
        public bool $semEtapaEntrega = false,
        public ?string $motivo = null,
    ) {}
}
