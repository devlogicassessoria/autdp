<?php

namespace App\Domain\Solicitacoes;

/**
 * Tipos (enum tipo_solicitacao) e canais de recebimento, com rótulos de tela (regras §5).
 */
final class Catalogo
{
    public const TIPOS = [
        'admissao' => 'Admissão',
        'ferias' => 'Férias',
        'rescisao' => 'Rescisão',
        'decimo_terceiro' => '13º avulso',
        'afastamento' => 'Afastamento',
        'rubricas' => 'Lançamento de rubricas',
        'outra' => 'Outra',
    ];

    public const CANAIS = [
        'onvio' => 'Onvio',
        'email' => 'E-mail',
        'digisac' => 'Digisac',
        'outro' => 'Outro',
    ];

    /** Status permitidos numa solicitação ("não aplicável" não existe aqui). */
    public const STATUS = ['pendente', 'em_andamento', 'aguardando_documentacao', 'revisao_interna', 'concluida', 'suspensa'];

    public static function tipo(string $tipo): string
    {
        return self::TIPOS[$tipo] ?? $tipo;
    }
}
