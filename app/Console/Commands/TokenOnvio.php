<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Gera o token do n8n para o endpoint dos avisos do Onvio. Mostra o token UMA vez (para a credencial
 * "Header Auth" do n8n) e a linha com o SHA-256 para o .env do servidor. Não grava nada em arquivo.
 */
class TokenOnvio extends Command
{
    protected $signature = 'dp:token-onvio';

    protected $description = 'Gera o token do n8n para POST /api/integracao/onvio/eventos (mostra o token e o hash para o .env)';

    public function handle(): int
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $token);

        $this->line('Token (copie agora para a credencial do n8n; não será mostrado de novo):');
        $this->line('');
        $this->line($token);
        $this->line('');
        $this->line('No n8n: credencial "Header Auth", nome Authorization, valor "Bearer <token acima>".');
        $this->line('No .env do servidor (só o hash):');
        $this->line('');
        $this->line("ONVIO_API_TOKEN_SHA256={$hash}");
        $this->line('');
        $this->line('Depois: php artisan config:cache (ou scripts/deploy.sh). O token anterior deixa de valer.');

        return self::SUCCESS;
    }
}
