<?php

namespace App\Domain\Solicitacoes;

use DomainException;

/** Regra de solicitação por demanda violada — mensagem pronta para a tela. */
class SolicitacaoException extends DomainException {}
