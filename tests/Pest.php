<?php

use App\Domain\Prazos\DefinicaoServico;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    preg_match_all("/^\('(\w+)','[^']*','[^']*',\s*(NULL|\d+)\s*,\s*'(\{.*?\})'\s*,\s*\d+\s*,\s*'\{([a-z_,]+)\}'\)/ms", $sql, $m, PREG_SET_ORDER);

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
