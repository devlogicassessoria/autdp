<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Senha provisória: só deixa acessar a troca de senha e o logout até o usuário definir a sua.
 */
class ExigirTrocaDeSenha
{
    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if ($u !== null && $u->deve_trocar_senha && ! $request->routeIs('senha', 'senha.salvar', 'logout')) {
            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                abort(403, 'Troque a senha provisória para continuar.');
            }

            return redirect()->route('senha');
        }

        return $next($request);
    }
}
