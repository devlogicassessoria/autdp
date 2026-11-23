<?php

namespace App\Domain\Competencias;

use DomainException;

/** Regra do ciclo da competência violada (mensagem pronta para a tela). */
class CompetenciaException extends DomainException {}
