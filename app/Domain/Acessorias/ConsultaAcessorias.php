<?php

namespace App\Domain\Acessorias;

/**
 * Resultado da consulta da empresa no Acessórias.
 */
final class ConsultaAcessorias
{
    public const OK = 'ok';

    /** "Nenhum dado encontrado.": a empresa não tem entrega do DP no período (não é erro). */
    public const SEM_DADOS = 'sem_dados';

    public const ERRO = 'erro';

    public const NAO_CONSULTADA = 'nao_consultada';

    public const TODAS = [self::OK, self::SEM_DADOS, self::ERRO, self::NAO_CONSULTADA];
}
