<?php

namespace App\Domain\Rotinas;

/**
 * O que a tela quer gravar num registro. Sempre traz o estado completo do formulário;
 * AtualizarRegistro compara com o banco e só grava (e audita) o que mudou.
 */
final readonly class AlteracaoRegistro
{
    public function __construct(
        /** updated_at lido ao abrir a atividade (trava otimista). */
        public string $versao,
        public string $status,
        public ?string $pendencias = null,
        public ?string $observacoes = null,
        public ?int $responsavelId = null,
        /** Só ao concluir: data da entrega/transmissão (Y-m-d). */
        public ?string $dataConclusao = null,
        /** Só ao concluir: confirmação explícita de entrega/transmissão (CLAUDE.md, regra 2). */
        public bool $entregaConfirmada = false,
        /** Só gerente: segunda confirmação para concluir sem a etapa de entrega marcada. */
        public bool $semEtapaEntrega = false,
        /** Suspender, mexer em "não aplicável" ou desfazer conclusão. */
        public ?string $motivo = null,
        /** Alteração em massa: identificador do lote, gravado no histórico de cada atividade. */
        public ?string $lote = null,
    ) {}
}
