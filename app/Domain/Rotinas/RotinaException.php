<?php

namespace App\Domain\Rotinas;

use DomainException;

/** Regra de edição de uma atividade (registro) violada — mensagem pronta para a tela. */
class RotinaException extends DomainException {}
