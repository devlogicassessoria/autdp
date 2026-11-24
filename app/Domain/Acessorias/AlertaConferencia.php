<?php

namespace App\Domain\Acessorias;

/**
 * Alertas da conferência (§6c). Coexistem com a situação; a tela filtra por eles.
 */
final class AlertaConferencia
{
    /** Status "Atrasada!" no Acessórias. Rótulo próprio: não é o "em atraso" interno (§3). */
    public const ACS_ATRASADA = 'acs_atrasada';

    /** Enviada há mais de N dias corridos e o cliente não abriu a guia. */
    public const GUIA_NAO_LIDA = 'guia_nao_lida';

    /** Concluída no DP e enviada no Acessórias com datas diferentes (só aviso). */
    public const DATA_CONCLUSAO_DIFERENTE = 'data_conclusao_diferente';

    public const ROTULOS = [
        self::ACS_ATRASADA => 'Atrasada no Acessórias',
        self::GUIA_NAO_LIDA => 'Guia não lida',
        self::DATA_CONCLUSAO_DIFERENTE => 'Data de conclusão diferente do envio',
    ];

    public static function rotulo(string $alerta): string
    {
        return self::ROTULOS[$alerta] ?? $alerta;
    }
}
