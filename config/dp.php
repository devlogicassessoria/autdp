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
];
