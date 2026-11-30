<?php

namespace App\Domain\Prazos;

use DateTimeInterface;

/**
 * "Em atraso" é calculado, nunca gravado: prazo < hoje e status não final.
 */
final class Situacao
{
    public const STATUS_FINAIS = ['concluida', 'nao_aplicavel', 'suspensa'];

    public const EM_ATRASO = 'em_atraso';

    /** Status gravados (status_atividade), na ordem de exibição. */
    public const STATUS = ['pendente', 'em_andamento', 'aguardando_documentacao', self::REVISAO_INTERNA, 'concluida', 'suspensa', 'nao_aplicavel'];

    /** Revisão interna (30/11/2026): não é final; entrar nela exige a etapa de entrega marcada. */
    public const REVISAO_INTERNA = 'revisao_interna';

    /** Rótulos de tela (regras §3); inclui a situação calculada "em atraso". */
    public const ROTULOS = [
        'pendente' => 'Pendente',
        'em_andamento' => 'Em andamento',
        'aguardando_documentacao' => 'Aguardando documentação',
        self::REVISAO_INTERNA => 'Revisão interna',
        'concluida' => 'Concluída',
        'suspensa' => 'Suspensa',
        'nao_aplicavel' => 'Não aplicável',
        self::EM_ATRASO => 'Em atraso',
    ];

    public static function rotulo(string $situacao): string
    {
        return self::ROTULOS[$situacao] ?? $situacao;
    }

    public static function emAtraso(DateTimeInterface|string|null $prazo, string $status, DateTimeInterface|string $hoje): bool
    {
        if ($prazo === null || in_array($status, self::STATUS_FINAIS, true)) {
            return false;
        }

        return Data::de($prazo) < Data::de($hoje);
    }

    /** Status efetivo para exibição (igual à view v_registros_situacao). */
    public static function de(DateTimeInterface|string|null $prazo, string $status, DateTimeInterface|string $hoje): string
    {
        return self::emAtraso($prazo, $status, $hoje) ? self::EM_ATRASO : $status;
    }
}
