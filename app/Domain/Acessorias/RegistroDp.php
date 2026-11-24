<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use App\Domain\Prazos\Situacao;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Lado DP da conferência: o registro empresa × serviço × competência.
 * Sem registro na competência = não criar este objeto (passar null ao classificador).
 */
final readonly class RegistroDp
{
    public const SEM_DOCUMENTO = 'sem_documento';

    public const DOCUMENTO_REPETIDO = 'documento_repetido';

    public ?DateTimeImmutable $dataConclusao;

    public function __construct(
        public string $status,
        DateTimeInterface|string|null $dataConclusao = null,
        /** Problema no cadastro do cliente: sem_documento | documento_repetido | null. */
        public ?string $problemaCadastro = null,
        /** Só informativo: competência fechada também é conferida e não muda a situação. */
        public bool $competenciaFechada = false,
    ) {
        if (! in_array($status, Situacao::STATUS, true)) {
            throw new InvalidArgumentException("Status do DP inválido: {$status}");
        }
        if ($problemaCadastro !== null && ! in_array($problemaCadastro, [self::SEM_DOCUMENTO, self::DOCUMENTO_REPETIDO], true)) {
            throw new InvalidArgumentException("Problema de cadastro inválido: {$problemaCadastro}");
        }

        $this->dataConclusao = $dataConclusao === null ? null : Data::de($dataConclusao);
    }

    public function aplicavel(): bool
    {
        return ! in_array($this->status, ['nao_aplicavel', 'suspensa'], true);
    }

    public function concluida(): bool
    {
        return $this->status === 'concluida';
    }
}
