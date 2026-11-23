<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // timestamptz com precisão padrão do Postgres (igual a database/schema.sql).
        Schema::defaultTimePrecision(null);

        // Papéis (CLAUDE.md): verificação no servidor, não só na tela.
        Gate::define('gerenciar', fn (User $u) => $u->ativo && $u->isGerente());
        Gate::define('editar', fn (User $u) => $u->ativo && $u->podeEditar());
        Gate::define('visualizar', fn (User $u) => $u->ativo);
    }
}
