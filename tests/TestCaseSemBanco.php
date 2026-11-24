<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Aplicação Laravel SEM banco (facades como Http, Sleep e config), para testes Unit que precisam do container.
 * A conexão padrão aponta para uma conexão inexistente: qualquer uso do banco falha na hora.
 * Não use RefreshDatabase/DatabaseTransactions com esta classe.
 */
abstract class TestCaseSemBanco extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'sem_banco_em_testes_unit');

        return $app;
    }
}
