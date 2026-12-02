<?php

namespace App\Services\Carteira;

/**
 * Resultado da leitura do CSV de empresas sem folha: o que seria criado e o que foi pulado.
 * Nenhuma lista guarda CNPJ/CPF em texto de relatório (LGPD).
 */
class PlanoEmpresasSemFolha
{
    /** Competência inicial das empresas novas (AAAA-MM-01). */
    public string $inicio = '';

    /** @var list<string> competências abertas a partir do início (ganham registros "não aplicável") */
    public array $competenciasAbertas = [];

    /** @var list<array{linha: int, codigo: string, razao_social: string, documento: ?string, codigo_dominio: bool}> */
    public array $novas = [];

    /** @var list<string> */
    public array $puladasCodigo = [];

    /** @var list<string> empresas novas com CNPJ/CPF igual ao de outra (cadastradas mesmo assim) */
    public array $compartilhamDocumento = [];

    public int $semDocumento = 0;

    /** @var list<string> */
    public array $avisos = [];

    /** @var list<string> */
    public array $erros = [];
}
