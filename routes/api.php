<?php

use App\Http\Controllers\Integracao\RegistrarEventoOnvioController;
use App\Http\Middleware\AutenticarIntegracaoOnvio;
use Illuminate\Support\Facades\Route;

/*
| Grupo "api" (prefixo /api): sem sessão, sem cookie, sem CSRF.
| Integração Onvio → n8n → Logic DP (docs/integracao-onvio-n8n.md, "Gravação pelo endpoint").
| Os limites de requisições ficam no middleware: um por IP só para falhas de autenticação,
| outro por token válido (assim tentativas com token errado não consomem o limite do n8n).
| Sem CORS (config/cors.php: paths vazio): a chamada é servidor a servidor.
*/
Route::post('/integracao/onvio/eventos', RegistrarEventoOnvioController::class)
    ->middleware(AutenticarIntegracaoOnvio::class)
    ->name('api.integracao.onvio.eventos');
