<?php

// Mensagens de validação em português (as telas do Logic DP usam pt_BR).
return [
    'required' => 'O campo :attribute é obrigatório.',
    'email' => 'Informe um e-mail válido.',
    'confirmed' => 'A confirmação de :attribute não confere.',
    'string' => 'O campo :attribute precisa ser texto.',
    'min' => [
        'string' => 'O campo :attribute precisa de pelo menos :min caracteres.',
    ],
    'max' => [
        'string' => 'O campo :attribute aceita no máximo :max caracteres.',
    ],
    'password' => [
        'letters' => 'A senha precisa ter letras.',
        'mixed' => 'A senha precisa ter letras maiúsculas e minúsculas.',
        'numbers' => 'A senha precisa ter números.',
        'symbols' => 'A senha precisa ter símbolos.',
        'uncompromised' => 'Esta senha apareceu em vazamentos de dados. Escolha outra.',
    ],
    'attributes' => [
        'senha' => 'nova senha',
        'senha_atual' => 'senha atual',
        'email' => 'e-mail',
        'password' => 'senha',
    ],
];
