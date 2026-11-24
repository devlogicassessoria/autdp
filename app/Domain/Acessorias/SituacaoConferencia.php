<?php

namespace App\Domain\Acessorias;

/**
 * Situações da conferência DP × Acessórias (regras §6c, tabela "Situações apontadas").
 * "Guia não lida" é um alerta (AlertaConferencia), não uma situação: coexiste com qualquer uma.
 */
final class SituacaoConferencia
{
    public const EM_DIA = 'em_dia';

    public const ENVIADO_ACESSORIAS_ABERTO_DP = 'enviado_acessorias_aberto_dp';

    public const CONCLUIDO_SEM_ENVIO = 'concluido_sem_envio';

    public const ABERTO_NOS_DOIS = 'aberto_nos_dois';

    public const APLICABILIDADE_DIFERENTE = 'aplicabilidade_diferente';

    public const SEM_OBRIGACAO_ACESSORIAS = 'sem_obrigacao_acessorias';

    public const FORA_DA_CARTEIRA = 'fora_da_carteira';

    public const VERIFICAR = 'verificar';

    /** Rótulos de tela, na ordem da tabela do §6c. */
    public const ROTULOS = [
        self::EM_DIA => 'Em dia',
        self::ENVIADO_ACESSORIAS_ABERTO_DP => 'Enviado no Acessórias, aberto no DP',
        self::CONCLUIDO_SEM_ENVIO => 'Concluído no DP sem envio no Acessórias',
        self::ABERTO_NOS_DOIS => 'Aberto nos dois',
        self::APLICABILIDADE_DIFERENTE => 'Aplicabilidade diferente',
        self::SEM_OBRIGACAO_ACESSORIAS => 'Sem a obrigação no Acessórias',
        self::FORA_DA_CARTEIRA => 'Fora da carteira',
        self::VERIFICAR => 'Verificar',
    ];

    public static function rotulo(string $situacao): string
    {
        return self::ROTULOS[$situacao] ?? $situacao;
    }
}
