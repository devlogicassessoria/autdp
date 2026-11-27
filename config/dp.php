<?php

return [
    /*
    | Primeiro usuário gerente, criado só pelo UsuarioGerenteSeeder.
    | Nunca colocar senha fixa no código.
    */
    'gerente' => [
        'email' => env('DP_GERENTE_EMAIL'),
        'senha' => env('DP_GERENTE_SENHA'),
        'nome' => env('DP_GERENTE_NOME', 'Coordenação DP'),
    ],

    // Pasta dos backups vista pela aplicação (montada só leitura) — usada por dp:verificar-instalacao --producao.
    'backup_dir' => env('DP_BACKUP_DIR'),

    /*
    | Acessórias (docs/regras-negocio.md §6c): SOMENTE LEITURA. O sistema só faz GET lá.
    | O token fica só no .env do servidor (ACESSORIAS_TOKEN), nunca no repositório.
    */
    'acessorias' => [
        'base_url' => env('ACESSORIAS_URL', 'https://api.acessorias.com'),
        'token' => env('ACESSORIAS_TOKEN'),
        // Departamento Pessoal no Acessórias.
        'departamento_id' => 3,
        // Segundos por requisição.
        'timeout' => 30,
        // Pausa entre chamadas (sequenciais; em paralelo a API devolve 429).
        'pausa_ms' => 600,
        // Tentativas por página em 429, erro de conexão ou 5xx (Retry-After ou espera crescente).
        'tentativas' => 6,
        // Consultas SEGUIDAS com erro que interrompem o lote (Acessórias provavelmente fora do ar). Mínimo 1.
        'max_erros_seguidos' => 5,
        // Guia enviada há mais de N dias corridos e não lida pelo cliente (prazo a confirmar com o DP).
        'dias_guia_nao_lida' => 5,
        // Horários (HH:MM separados por vírgula, America/Sao_Paulo) da atualização automática nos dias úteis
        // (decisão de 25/11/2026). Mais horários = data de "lida" detectada mais precisa (§6c).
        'horarios' => env('ACESSORIAS_HORARIOS', '07:00,12:00,17:00'),
        // Serviço interno → nomes exatos da obrigação no Acessórias (confirmado pelo DP em 24/11/2026).
        // A GUIA DAE (doméstica) vale para fgts e inss.
        'mapa' => [
            'folha' => ['RecibodePagamento', 'Recibo de Pagamento - Doméstica'],
            'fgts' => ['GUIA FGTS', 'GUIA DAE'],
            'inss' => ['GUIA DARF INSS-IRRF', 'GUIA DAE'],
        ],
    ],

    /*
    | Endpoint dos avisos do Onvio (POST /api/integracao/onvio/eventos), chamado pelo n8n.
    | No .env fica só o SHA-256 (hex) do token: ONVIO_API_TOKEN_SHA256 (gere com php artisan dp:token-onvio).
    | Vazio ou fora do formato = integração desligada (o endpoint responde 503).
    */
    'integracao' => [
        'onvio_token_sha256' => env('ONVIO_API_TOKEN_SHA256'),
        // Pedidos AUTENTICADOS por minuto, contados pelo token (o n8n manda um aviso por chamada).
        'onvio_limite_por_minuto' => (int) env('ONVIO_API_LIMITE_POR_MINUTO', 120),
        // Tentativas NÃO autorizadas (401/503) por minuto e por IP; estourou, 429. Não afeta o token válido.
        'onvio_limite_falhas_por_minuto' => (int) env('ONVIO_API_LIMITE_FALHAS_POR_MINUTO', 20),
        // Tamanho máximo do corpo, em bytes (um aviso tem ~1 KB). O Caddy já barra acima de 32 KB em /api/*.
        'onvio_max_bytes' => 32 * 1024,
    ],
];
