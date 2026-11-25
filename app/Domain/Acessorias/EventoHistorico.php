<?php

namespace App\Domain\Acessorias;

use DateTimeImmutable;

/**
 * Um evento normalizado do histórico de uma entrega do Acessórias (docs/regras-negocio.md §6c).
 *
 * LGPD: só data/hora, tipo, situação (de → para, valores conhecidos), canal e se houve anexo.
 * Nunca nome, e-mail, telefone, IP, nome de arquivo ou texto livre.
 */
final readonly class EventoHistorico
{
    public const STATUS = 'status';

    public const ENVIO = 'envio';

    public const VISUALIZACAO = 'visualizacao';

    public const ANEXO = 'anexo';

    public const OUTRO = 'outro';

    public const TIPOS = [self::STATUS, self::ENVIO, self::VISUALIZACAO, self::ANEXO, self::OUTRO];

    public const CANAL_AGENDAMENTO = 'agendamento';

    public const CANAL_EMAIL = 'email';

    public const CANAL_WHATSAPP = 'whatsapp';

    public const CANAL_EMAIL_WHATSAPP = 'email_whatsapp';

    public const CANAL_LINK_EMAIL = 'link_email';

    /** Canais de envio da guia (o link do e-mail é canal de visualização). */
    public const CANAIS_ENVIO = [self::CANAL_AGENDAMENTO, self::CANAL_EMAIL, self::CANAL_WHATSAPP, self::CANAL_EMAIL_WHATSAPP];

    public const CANAIS = [...self::CANAIS_ENVIO, self::CANAL_LINK_EMAIL];

    public const ROTULOS_TIPO = [
        self::STATUS => 'Mudança de situação',
        self::ENVIO => 'Envio da guia',
        self::VISUALIZACAO => 'Visualização',
        self::ANEXO => 'Anexo enviado',
        self::OUTRO => 'Outro registro',
    ];

    public const ROTULOS_CANAL = [
        self::CANAL_AGENDAMENTO => 'agendamento',
        self::CANAL_EMAIL => 'e-mail',
        self::CANAL_WHATSAPP => 'WhatsApp',
        self::CANAL_EMAIL_WHATSAPP => 'e-mail e WhatsApp',
        self::CANAL_LINK_EMAIL => 'link do e-mail',
    ];

    public function __construct(
        /** Instante em America/Sao_Paulo. */
        public DateTimeImmutable $ocorridoEm,
        public string $tipo,
        /** Situação anterior (só valores conhecidos de StatusAcessorias). */
        public ?string $statusDe = null,
        public ?string $statusPara = null,
        public ?string $canal = null,
        /** Só para status/anexo: houve anexo no registro. null nos demais tipos. */
        public ?bool $comAnexo = null,
    ) {}

    public static function rotuloTipo(string $tipo): string
    {
        return self::ROTULOS_TIPO[$tipo] ?? $tipo;
    }

    public static function rotuloCanal(?string $canal): ?string
    {
        return $canal === null ? null : (self::ROTULOS_CANAL[$canal] ?? $canal);
    }
}
