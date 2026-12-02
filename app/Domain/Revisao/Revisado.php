<?php

namespace App\Domain\Revisao;

use App\Domain\Prazos\Situacao;
use DateTimeInterface;

/**
 * Check "Revisado" da revisão interna (decisão de 02/12/2026, regras §3 e §5), igual em atividades e solicitações:
 * - só se marca/desmarca com o status gravado em revisao_interna (quem pode editar; sem restrição de "outra pessoa");
 * - concluir a partir da revisão exige "Revisado" marcado — para todos, inclusive a gerência;
 * - ao mudar de status, só a conclusão mantém o "Revisado" (fica registrado quem revisou); entrar de novo em revisão,
 *   devolver ou sair por outro caminho limpa.
 */
final class Revisado
{
    public const MSG_CONCLUIR = 'Marque “Revisado” antes de concluir.';

    public const MSG_FORA_DA_REVISAO = 'Só dá para marcar ou desmarcar “Revisado” com o status em revisão interna (salve o status antes).';

    /** "Revisado" só existe na revisão interna gravada (o status do formulário ainda não salvo não conta). */
    public static function podeMarcar(string $statusGravado): bool
    {
        return $statusGravado === Situacao::REVISAO_INTERNA;
    }

    /** Recusa (mensagem) ao concluir a partir da revisão sem "Revisado"; null quando pode seguir. */
    public static function problemaAoConcluir(string $de, string $para, DateTimeInterface|string|null $revisadoEm): ?string
    {
        return $de === Situacao::REVISAO_INTERNA && $para === 'concluida' && $revisadoEm === null ? self::MSG_CONCLUIR : null;
    }

    /** Ao mudar de status, o "Revisado" só continua na conclusão. */
    public static function mantemAoMudar(string $para): bool
    {
        return $para === 'concluida';
    }
}
