<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica o n8n no endpoint dos avisos do Onvio: header "Authorization: Bearer <token>".
 * O servidor guarda só o SHA-256 do token (dp.integracao.onvio_token_sha256); comparação em tempo constante.
 * Sem hash configurado (ou fora do formato), fail closed: 503.
 *
 * Dois limites separados, para quem erra o token não travar o n8n (mesmo que todos pareçam vir do mesmo IP):
 * - por IP, só para tentativas NÃO autorizadas (401/503): estourou, 429 até a janela acabar;
 * - por token válido, para os pedidos autenticados (dp.integracao.onvio_limite_por_minuto).
 */
class AutenticarIntegracaoOnvio
{
    public function handle(Request $request, Closure $next): Response
    {
        $esperado = strtolower(trim((string) config('dp.integracao.onvio_token_sha256')));
        $configurada = (bool) preg_match('/^[0-9a-f]{64}$/', $esperado);

        // \z (e não $): "$" aceitaria uma quebra de linha no fim do header.
        $header = (string) $request->headers->get('Authorization', '');
        $token = preg_match('/^Bearer ([A-Za-z0-9\-._~+\/]+=*)\z/', $header, $m) ? $m[1] : null;

        if ($configurada && $token !== null && hash_equals($esperado, hash('sha256', $token))) {
            // Chave derivada do hash (o próprio hash não vai para o cache).
            $chave = 'integracao-onvio|token|'.hash('sha256', 'limite|'.$esperado);
            if (RateLimiter::tooManyAttempts($chave, $this->limite('onvio_limite_por_minuto', 120))) {
                return $this->limiteExcedido($chave);
            }
            RateLimiter::hit($chave, 60);

            return $next($request);
        }

        $chave = 'integracao-onvio|falhas|'.$request->ip();
        if (RateLimiter::tooManyAttempts($chave, $this->limite('onvio_limite_falhas_por_minuto', 20))) {
            return $this->limiteExcedido($chave);
        }
        RateLimiter::hit($chave, 60);

        if (! $configurada) {
            Log::warning('integracao_onvio', ['status' => 503, 'resultado' => 'nao_configurada']);

            return new JsonResponse(['erro' => 'integração não configurada'], 503);
        }

        Log::warning('integracao_onvio', ['status' => 401, 'resultado' => 'nao_autorizado']);

        return new JsonResponse(['erro' => 'não autorizado'], 401, ['WWW-Authenticate' => 'Bearer']);
    }

    private function limite(string $chave, int $padrao): int
    {
        return max(1, (int) config("dp.integracao.{$chave}", $padrao));
    }

    private function limiteExcedido(string $chave): JsonResponse
    {
        Log::warning('integracao_onvio', ['status' => 429, 'resultado' => 'limite_excedido']);

        return new JsonResponse(['erro' => 'limite de requisições excedido'], 429,
            ['Retry-After' => (string) max(1, RateLimiter::availableIn($chave))]);
    }
}
