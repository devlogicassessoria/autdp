<?php

use App\Domain\Competencias\CompetenciaEscolhida;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SenhaController;
use App\Http\Controllers\ExportarCompetenciaController;
use App\Http\Middleware\ExigirTrocaDeSenha;
use App\Http\Middleware\UsuarioAtivo;
use App\Livewire\Clientes;
use App\Livewire\Competencias;
use App\Livewire\ConferenciaAcessorias;
use App\Livewire\Cronograma;
use App\Livewire\Equipe;
use App\Livewire\Painel;
use App\Livewire\PendenciasOnvio;
use App\Livewire\Rotinas;
use App\Livewire\Solicitacoes;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:20,1');
});

Route::middleware(['auth', UsuarioAtivo::class, ExigirTrocaDeSenha::class])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::get('/senha', [SenhaController::class, 'edit'])->name('senha');
    Route::put('/senha', [SenhaController::class, 'update'])->middleware('throttle:10,1')->name('senha.salvar');
    Route::redirect('/', '/rotinas');
    Route::livewire('/competencias', Competencias::class)->name('competencias');
    Route::livewire('/solicitacoes', Solicitacoes::class)->name('solicitacoes');
    Route::livewire('/onvio', PendenciasOnvio::class)->name('onvio');
    Route::livewire('/acessorias', ConferenciaAcessorias::class)->name('acessorias');
    Route::livewire('/clientes', Clientes::class)->name('clientes');
    Route::livewire('/equipe', Equipe::class)->name('equipe');
    Route::livewire('/competencias/{competencia}/rotinas', Rotinas::class)->whereNumber('competencia')->name('rotinas');

    Route::livewire('/competencias/{competencia}/painel', Painel::class)->whereNumber('competencia')->name('painel');
    Route::livewire('/competencias/{competencia}/cronograma', Cronograma::class)->whereNumber('competencia')->name('cronograma');
    Route::post('/competencias/{competencia}/excel', ExportarCompetenciaController::class)
        ->whereNumber('competencia')->middleware('throttle:10,1')->name('competencias.excel');

    // Atalhos (abas, logo, login): a competência em que a pessoa está trabalhando; sem escolha, a aberta mais recente.
    foreach (['rotinas', 'painel', 'cronograma'] as $tela) {
        Route::get("/{$tela}", function () use ($tela) {
            $competencia = CompetenciaEscolhida::atual();

            return $competencia ? redirect()->route($tela, $competencia) : redirect()->route('competencias');
        })->name("{$tela}.atual");
    }
});
