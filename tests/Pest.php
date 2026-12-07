<?php

use App\Domain\Prazos\DefinicaoServico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/*
| Feature: aplicação Laravel + Postgres de teste (logic_dp_test), banco recriado a cada teste.
| Unit: classes puras, sem Laravel.
*/
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Feriados da carga inicial, lidos de database/seeds/feriados.sql (mesma fonte do seeder).
 *
 * @return list<string>
 */
function feriadosDaCarga(): array
{
    preg_match_all("/\('(\d{4}-\d{2}-\d{2})'/", file_get_contents(__DIR__.'/../database/seeds/feriados.sql'), $m);

    return $m[1];
}

/**
 * Catálogo de serviços lido de database/seeds/servicos.sql (mesma fonte do seeder).
 *
 * @return array<string, DefinicaoServico>
 */
function catalogoDaCarga(): array
{
    $sql = file_get_contents(__DIR__.'/../database/seeds/servicos.sql');
    preg_match_all("/^\('(\w+)','[^']*','[^']*',\s*(NULL|\d+)\s*,\s*'(\{.*?\})'\s*,\s*\d+\s*,\s*'\{([a-z_,]+)\}'(?:\s*,\s*'[^']*')?\)/ms", $sql, $m, PREG_SET_ORDER);

    $catalogo = [];
    foreach ($m as [, $codigo, $mes, $json, $tipos]) {
        $catalogo[$codigo] = new DefinicaoServico(
            $codigo,
            json_decode($json, true, flags: JSON_THROW_ON_ERROR),
            explode(',', $tipos),
            $mes === 'NULL' ? null : (int) $mes,
        );
    }

    return $catalogo;
}

/**
 * Lê um .xlsx: nome da aba → linhas (valores).
 *
 * @return array<string, list<list<mixed>>>
 */
function lerPlanilha(string $arquivo): array
{
    $reader = new Reader;
    $reader->open($arquivo);
    $abas = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $abas[$sheet->getName()][] = $row->toArray();
        }
    }
    $reader->close();

    return $abas;
}

/**
 * Estado de uma caixa de etapa no HTML renderizado pela tela: o <li> (com o wire:key) e se a caixa sai marcada.
 * Procura a caixa pela chamada do wire:change (ex.: "marcarEtapa(12,").
 *
 * @return array{chave: string, marcada: bool}|null
 */
function caixaDeEtapa(string $html, string $chamada): ?array
{
    $padrao = '/<li wire:key="([^"]+)">\s*<label>\s*<input type="checkbox"([^>]*)wire:change="'.preg_quote($chamada, '/').'/s';
    if (! preg_match($padrao, $html, $m)) {
        return null;
    }

    return ['chave' => $m[1], 'marcada' => (bool) preg_match('/\schecked(?:="checked")?\s/', $m[2].' ')];
}
