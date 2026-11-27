<?php

namespace App\Providers;

use App\Http\Middleware\ExigirTrocaDeSenha;
use App\Http\Middleware\UsuarioAtivo;
use App\Models\Competencia;
use App\Models\Registro;
use App\Models\Solicitacao;
use App\Models\User;
use App\Policies\CompetenciaPolicy;
use App\Policies\RegistroPolicy;
use App\Policies\SolicitacaoPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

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
        // Atualização manual da conferência com o Acessórias (§6c): só a gerência dispara.
        Gate::define('atualizar-conferencia-acessorias', fn (User $u) => $u->ativo && $u->isGerente());

        Gate::policy(Competencia::class, CompetenciaPolicy::class);
        Gate::policy(Registro::class, RegistroPolicy::class);
        Gate::policy(Solicitacao::class, SolicitacaoPolicy::class);

        // Limites do endpoint dos avisos do Onvio: em App\Http\Middleware\AutenticarIntegracaoOnvio.

        // Também nas requisições /livewire/update (ações e re-render dos componentes).
        Livewire::addPersistentMiddleware([UsuarioAtivo::class, ExigirTrocaDeSenha::class]);
    }
}
