<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Classifica empresa × serviço × competência na conferência DP × Acessórias (regras §6c).
 * Só aponta: não altera registro, não sugere conclusão e não compara prazos.
 */
final class ClassificadorConferencia
{
    public const DIAS_GUIA_NAO_LIDA_PADRAO = 5;

    public function __construct(
        /** Guia não lida: alerta quando hoje − envio > N dias corridos. */
        private readonly int $diasGuiaNaoLida = self::DIAS_GUIA_NAO_LIDA_PADRAO,
    ) {
        if ($diasGuiaNaoLida < 0) {
            throw new InvalidArgumentException('Dias para guia não lida não pode ser negativo.');
        }
    }

    /**
     * @param  RegistroDp|null  $dp  null = sem registro da empresa × serviço na competência
     * @param  string  $consulta  constante de ConsultaAcessorias
     * @param  list<EntregaConferida>  $entregas  entregas já mapeadas para o serviço
     * @return ResultadoConferencia|null null = sem registro no DP e sem entrega (sem linha)
     */
    public function classificar(?RegistroDp $dp, string $consulta, array $entregas, DateTimeInterface|string $hoje): ?ResultadoConferencia
    {
        $entregas = array_values($entregas);

        if ($dp === null && $entregas === []) {
            return null;
        }

        $motivos = $this->motivosVerificar($dp, $consulta, $entregas);
        if ($motivos !== []) {
            return new ResultadoConferencia(SituacaoConferencia::VERIFICAR, [], $motivos);
        }

        $entrega = $entregas[0] ?? null;
        $grupo = $entrega === null ? null : StatusAcessorias::grupo($entrega->statusAcs);

        return new ResultadoConferencia(
            $this->situacao($dp, $grupo),
            $this->alertas($dp, $entrega, $grupo, Data::de($hoje)),
        );
    }

    /** @return list<string> */
    private function motivosVerificar(?RegistroDp $dp, string $consulta, array $entregas): array
    {
        $motivos = [];

        if ($dp?->problemaCadastro === RegistroDp::SEM_DOCUMENTO) {
            $motivos[] = MotivoVerificar::CADASTRO_SEM_DOCUMENTO;
        } elseif ($dp?->problemaCadastro === RegistroDp::DOCUMENTO_REPETIDO) {
            $motivos[] = MotivoVerificar::CADASTRO_DOCUMENTO_REPETIDO;
        }

        if ($consulta === ConsultaAcessorias::ERRO) {
            $motivos[] = MotivoVerificar::CONSULTA_ERRO;
        } elseif ($consulta === ConsultaAcessorias::NAO_CONSULTADA) {
            $motivos[] = MotivoVerificar::CONSULTA_NAO_CONSULTADA;
        } elseif ($consulta === ConsultaAcessorias::SEM_DADOS && $entregas !== []) {
            $motivos[] = MotivoVerificar::CONSULTA_INCOERENTE;
        } elseif (! in_array($consulta, ConsultaAcessorias::TODAS, true)) {
            throw new InvalidArgumentException("Resultado de consulta inválido: {$consulta}");
        }

        if (count($entregas) > 1) {
            $motivos[] = MotivoVerificar::ENTREGAS_MULTIPLAS;
        }

        foreach ($entregas as $entrega) {
            $grupo = StatusAcessorias::grupo($entrega->statusAcs);
            if ($grupo === null) {
                $motivos[] = MotivoVerificar::STATUS_ACS_DESCONHECIDO;
            } elseif ($grupo !== StatusAcessorias::ENVIADO && $entrega->enviadoEm !== null) {
                $motivos[] = MotivoVerificar::ENVIO_INCONSISTENTE;
            }
        }

        return array_values(array_unique($motivos));
    }

    /** Regras 3 a 10 (já sem casos de "verificar"); $grupo null = sem a obrigação no Acessórias. */
    private function situacao(?RegistroDp $dp, ?string $grupo): string
    {
        if ($dp === null) {
            return SituacaoConferencia::FORA_DA_CARTEIRA;
        }

        if (! $dp->aplicavel()) {
            return $grupo === null || $grupo === StatusAcessorias::DISPENSADA
                ? SituacaoConferencia::EM_DIA
                : SituacaoConferencia::APLICABILIDADE_DIFERENTE;
        }

        return match ($grupo) {
            StatusAcessorias::DISPENSADA => SituacaoConferencia::APLICABILIDADE_DIFERENTE,
            null => $dp->concluida() ? SituacaoConferencia::CONCLUIDO_SEM_ENVIO : SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS,
            StatusAcessorias::ENVIADO => $dp->concluida() ? SituacaoConferencia::EM_DIA : SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP,
            StatusAcessorias::NAO_ENVIADO => $dp->concluida() ? SituacaoConferencia::CONCLUIDO_SEM_ENVIO : SituacaoConferencia::ABERTO_NOS_DOIS,
        };
    }

    /** @return list<string> */
    private function alertas(?RegistroDp $dp, ?EntregaConferida $entrega, ?string $grupo, \DateTimeImmutable $hoje): array
    {
        if ($entrega === null) {
            return [];
        }

        $alertas = [];

        if (StatusAcessorias::atrasada($entrega->statusAcs)) {
            $alertas[] = AlertaConferencia::ACS_ATRASADA;
        }

        if ($grupo === StatusAcessorias::ENVIADO && $entrega->enviadoEm !== null) {
            // Compara só o dia (Y-m-d): objetos de data podem vir com fuso/classe diferentes.
            $enviado = $entrega->enviadoEm->format('Y-m-d');
            $dias = (int) (new \DateTimeImmutable($enviado.' UTC'))
                ->diff(new \DateTimeImmutable($hoje->format('Y-m-d').' UTC'))->format('%r%a');
            if (! $entrega->guiaLida && $dias > $this->diasGuiaNaoLida) {
                $alertas[] = AlertaConferencia::GUIA_NAO_LIDA;
            }

            if ($dp !== null && $dp->concluida() && $dp->dataConclusao?->format('Y-m-d') !== $enviado) {
                $alertas[] = AlertaConferencia::DATA_CONCLUSAO_DIFERENTE;
            }
        }

        return $alertas;
    }
}
