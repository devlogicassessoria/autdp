<?php

namespace App\Domain\Rotinas;

/**
 * O que a tela quer aplicar a várias atividades de um mesmo serviço (alteração em massa nas Rotinas, 30/11/2026).
 * Responsável, "não aplicável" e desfazer conclusão não entram: só na edição individual.
 */
final readonly class AlteracaoEmMassa
{
    public const NAO_ALTERAR = 'nao_alterar';

    public const ACRESCENTAR = 'acrescentar';

    public const SUBSTITUIR = 'substituir';

    public const MODOS_TEXTO = [self::NAO_ALTERAR, self::ACRESCENTAR, self::SUBSTITUIR];

    /** Máximo de atividades por lote (a confirmar pela coordenação). */
    public const LIMITE = 100;

    /** Status que a massa pode aplicar (sem nao_aplicavel). */
    public const STATUS = ['pendente', 'aguardando_documentacao', 'em_andamento', 'revisao_interna', 'concluida', 'suspensa'];

    public function __construct(
        public int $competenciaId,
        public string $servico,
        /** @var array<int, string|null> id da atividade → versão (updated_at) lida ao montar a seleção */
        public array $versoes,
        /** null = não alterar o status */
        public ?string $status = null,
        /** @var array<int, bool> etapa (servico_etapas.id) → marcar (true) ou desmarcar (false) */
        public array $etapas = [],
        public string $pendenciasModo = self::NAO_ALTERAR,
        public ?string $pendencias = null,
        public string $observacoesModo = self::NAO_ALTERAR,
        public ?string $observacoes = null,
        /** Motivo único do lote (suspensa). */
        public ?string $motivo = null,
        public ?string $dataConclusao = null,
        public bool $entregaConfirmada = false,
        /**
         * Só gerente: segunda confirmação do lote para concluir sem a etapa de entrega — vale só para estas atividades
         * (as que a tela mostrou na confirmação).
         *
         * @var list<int>
         */
        public array $semEtapaEntrega = [],
    ) {}

    /**
     * Impressão digital do lote revisado (sem a segunda confirmação, que é marcada depois da revisão):
     * a tela confere que o que vai ser aplicado é o mesmo que foi mostrado na confirmação.
     */
    public function assinatura(): string
    {
        $dados = get_object_vars($this);
        unset($dados['semEtapaEntrega']);
        ksort($dados['versoes']);
        ksort($dados['etapas']);

        return hash('sha256', json_encode($dados, JSON_THROW_ON_ERROR));
    }
}
