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
        // Horário (HH:MM, America/Sao_Paulo) da atualização automática nos dias úteis — a confirmar pela coordenação.
        'horario' => env('ACESSORIAS_HORARIO', '07:00'),
        // Serviço interno → nomes exatos da obrigação no Acessórias (confirmado pelo DP em 24/11/2026).
        // A GUIA DAE (doméstica) vale para fgts e inss.
        'mapa' => [
            'folha' => ['RecibodePagamento', 'Recibo de Pagamento - Doméstica'],
            'fgts' => ['GUIA FGTS', 'GUIA DAE'],
            'inss' => ['GUIA DARF INSS-IRRF', 'GUIA DAE'],
        ],
    ],
];
