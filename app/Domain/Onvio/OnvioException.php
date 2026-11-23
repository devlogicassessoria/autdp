<?php

namespace App\Domain\Onvio;

use DomainException;

/** Regra da integração Onvio violada — mensagem pronta para a tela. */
class OnvioException extends DomainException {}
