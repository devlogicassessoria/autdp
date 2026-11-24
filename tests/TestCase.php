<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** Único schema que os testes podem apagar e recriar (banco compartilhado projetosdev). */
    public const SCHEMA_DE_TESTE = 'logic_dp_test';

    /**
     * Trava ANTES do RefreshDatabase (que roda no setUp, depois de criar a aplicação): o migrate:fresh
     * apaga TUDO o que estiver no search_path. Se a conexão não estiver presa exatamente em
     * logic_dp_test, aborta sem tocar no banco. Também cria o schema de teste na 1ª execução.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $searchPath = (string) $app['config']->get('database.connections.pgsql.search_path');
        if ($searchPath !== self::SCHEMA_DE_TESTE || $app['config']->get('database.default') !== 'pgsql') {
            throw new RuntimeException("Testes abortados: search_path deveria ser só '".self::SCHEMA_DE_TESTE."' (está '{$searchPath}'). "
                .'Confira DB_SCHEMA no phpunit.xml — nunca rode os testes contra logic_dp ou outros schemas.');
        }
        $app['db']->statement('CREATE SCHEMA IF NOT EXISTS '.self::SCHEMA_DE_TESTE);

        return $app;
    }
}
