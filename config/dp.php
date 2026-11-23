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
];
