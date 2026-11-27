<?php

/*
| CORS fechado: nenhuma rota libera chamadas de navegador de outra origem.
| O único cliente de /api (o n8n) chama servidor a servidor e não precisa de CORS.
| Sem este arquivo o Laravel usaria o padrão (paths api/*, allowed_origins *).
*/
return [

    'paths' => [],

    'allowed_methods' => [],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [],

    'allowed_headers' => [],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
