<?php

namespace App\Domain\Revisao;

use App\Domain\Prazos\Situacao;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Auditoria (decisão de 08/12/2026, regras §3 "Auditoria"), igual em atividades e solicitações.
 *
 * Uma regra só, sem caso especial de grupo ou segmento: empresa COM auditor (empresas.auditor_id, o atual) só conclui
 * a partir da revisão interna com "Revisado" e "Auditado" — para todos, inclusive a gerência; empresa sem auditor
 * segue como antes. "Auditado" só se marca com o status gravado em revisão e "Revisado" marcado, pelo auditor da
 * empresa ou pela gerência. Ao mudar de status vale o mesmo do "Revisado" (só a conclusão mantém).
 */
final class Auditoria
{
    public const MSG_CONCLUIR = 'Empresa com auditoria: ponha em revisão interna, marque “Revisado” e aguarde “Auditado” antes de concluir.';

    public const MSG_FORA_DA_REVISAO = 'Só dá para marcar ou desmarcar “Auditado” com o status em revisão interna e “Revisado” marcado.';

    public const MSG_SEM_AUDITOR = 'Esta empresa não tem auditor: não há auditoria a marcar.';

    public const MSG_DEVOLVER_FORA = 'Só dá para devolver pela auditoria o que está em revisão interna.';

    public const MSG_MOTIVO = 'Informe o motivo da devolução (fica no histórico — sem nome de funcionário nem dado de saúde).';

    /** Auditor atual da empresa; null = empresa sem auditoria. */
    public static function auditorDaEmpresa(?int $empresaId): ?int
    {
        if ($empresaId === null) {
            return null;
        }
        // sharedLock: dentro da transação de quem conclui, a troca do auditor (SalvarCliente trava a empresa) espera.
        $id = DB::table('empresas')->where('id', $empresaId)->sharedLock()->value('auditor_id');

        return $id === null ? null : (int) $id;
    }

    /** Pode marcar "Auditado" / devolver: a gerência ou o auditor (cargo) da própria empresa. */
    public static function podeAuditar(User $usuario, ?int $auditorDaEmpresa): bool
    {
        return $usuario->ativo && $auditorDaEmpresa !== null
            && ($usuario->isGerente() || ($usuario->isAuditor() && $usuario->id === $auditorDaEmpresa));
    }

    /** "Auditado" só existe na revisão interna gravada, com "Revisado" marcado. */
    public static function podeMarcar(string $statusGravado, DateTimeInterface|string|null $revisadoEm): bool
    {
        return $statusGravado === Situacao::REVISAO_INTERNA && $revisadoEm !== null;
    }

    /**
     * Recusa (mensagem) ao concluir sem a auditoria completa numa empresa com auditor; null quando pode seguir.
     * Vale vindo de qualquer status: concluir direto (sem a revisão) é recusado.
     */
    public static function problemaAoConcluir(string $de, string $para, bool $exigida, DateTimeInterface|string|null $revisadoEm, DateTimeInterface|string|null $auditadoEm): ?string
    {
        if (! $exigida || $para !== 'concluida' || $de === 'concluida') {
            return null;
        }

        return $de === Situacao::REVISAO_INTERNA && $revisadoEm !== null && $auditadoEm !== null ? null : self::MSG_CONCLUIR;
    }

    /** Ao mudar de status, o "Auditado" só continua na conclusão (como o "Revisado"). */
    public static function mantemAoMudar(string $para): bool
    {
        return Revisado::mantemAoMudar($para);
    }

    /**
     * Folha de empresa com auditor: a etapa de entrega só é marcada em revisão com "Revisado" e "Auditado".
     * Recusa (mensagem) ou null.
     */
    public static function problemaEntregaFolha(string $status, DateTimeInterface|string|null $revisadoEm, DateTimeInterface|string|null $auditadoEm, string $etapa): ?string
    {
        return $status === Situacao::REVISAO_INTERNA && $revisadoEm !== null && $auditadoEm !== null
            ? null
            : "Empresa com auditoria: ponha em revisão interna, marque “Revisado” e aguarde “Auditado” antes de “{$etapa}”.";
    }
}
