<?php

namespace App\Domain\Acessorias;

/**
 * Por que a linha caiu em "Verificar" (§6c). Nunca se escolhe uma entrega sozinho.
 */
final class MotivoVerificar
{
    /** Sem CNPJ/CPF ou com documento fora do padrão (não é consultado no Acessórias). */
    public const CADASTRO_SEM_DOCUMENTO = 'cadastro_sem_documento';

    public const CADASTRO_DOCUMENTO_REPETIDO = 'cadastro_documento_repetido';

    public const CONSULTA_ERRO = 'consulta_erro';

    public const CONSULTA_NAO_CONSULTADA = 'consulta_nao_consultada';

    /** Consulta veio "sem dados", mas chegaram entregas: entrada incoerente. */
    public const CONSULTA_INCOERENTE = 'consulta_incoerente';

    public const ENTREGAS_MULTIPLAS = 'entregas_multiplas';

    public const STATUS_ACS_DESCONHECIDO = 'status_acs_desconhecido';

    /** Data de envio preenchida com status de não enviada ou "Dispensada". */
    public const ENVIO_INCONSISTENTE = 'envio_inconsistente';

    public const ROTULOS = [
        self::CADASTRO_SEM_DOCUMENTO => 'Cliente sem CNPJ/CPF válido no cadastro',
        self::CADASTRO_DOCUMENTO_REPETIDO => 'CNPJ/CPF repetido no cadastro',
        self::CONSULTA_ERRO => 'Erro na consulta ao Acessórias',
        self::CONSULTA_NAO_CONSULTADA => 'Empresa ainda não consultada no Acessórias',
        self::CONSULTA_INCOERENTE => 'Consulta sem dados, mas com entrega',
        self::ENTREGAS_MULTIPLAS => 'Mais de uma entrega no Acessórias para o mesmo serviço',
        self::STATUS_ACS_DESCONHECIDO => 'Situação desconhecida no Acessórias',
        self::ENVIO_INCONSISTENTE => 'Data de envio com situação de não enviada ou Dispensada',
    ];

    public static function rotulo(string $motivo): string
    {
        return self::ROTULOS[$motivo] ?? $motivo;
    }
}
