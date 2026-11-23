<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Middleware\UsuarioAtivo;
use App\Livewire\Competencias;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:20,1');
});

Route::middleware(['auth', UsuarioAtivo::class])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::redirect('/', '/competencias');
    Route::livewire('/competencias', Competencias::class)->name('competencias');
});
