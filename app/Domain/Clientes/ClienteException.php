<?php

namespace App\Domain\Clientes;

use DomainException;

/** Erro de regra no cadastro de clientes — a mensagem vai para a tela. */
class ClienteException extends DomainException {}
