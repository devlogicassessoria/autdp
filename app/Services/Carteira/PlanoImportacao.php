<?php

namespace App\Services\Carteira;

/**
 * Resultado da leitura do CSV: o que seria criado, alterado ou apenas reportado.
 */
class PlanoImportacao
{
    /** @var list<array<string, mixed>> */
    public array $novas = [];

    /** @var list<array{codigo: string, razao_social: string, campos: array<string, array{0: mixed, 1: mixed}>}> */
    public array $alteradas = [];

    public int $semAlteracao = 0;

    /** @var list<string> empresas ativas no cadastro que não vieram no arquivo */
    public array $ausentes = [];

    /** @var array<string, string> chave sem acento → nome do analista que será criado */
    public array $analistasNovos = [];

    /** @var list<string> */
    public array $avisos = [];

    /** @var list<string> */
    public array $erros = [];

    /**
     * Empresas (novas ou alteradas) que ficarão com marcação de revisão vinda da importação.
     *
     * @return list<string>
     */
    public function comRevisao(): array
    {
        $lista = [];
        foreach ($this->novas as $n) {
            if ($n['revisar'] !== null) {
                $lista[] = "{$n['codigo']} — {$n['revisar']}";
            }
        }
        foreach ($this->alteradas as $a) {
            if (isset($a['campos']['revisar']) && $a['campos']['revisar'][1] !== null) {
                $lista[] = "{$a['codigo']} — {$a['campos']['revisar'][1]}";
            }
        }

        return $lista;
    }

    /**
     * @return array<string, int>
     */
    public function contagemPorTipoFolha(): array
    {
        $contagem = [];
        foreach ($this->novas as $n) {
            $tipo = $n['tipo_folha'] ?? 'sem_folha';
            $contagem[$tipo] = ($contagem[$tipo] ?? 0) + 1;
        }

        return $contagem;
    }
}
