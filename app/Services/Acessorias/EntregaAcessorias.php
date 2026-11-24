<?php

namespace App\Services\Acessorias;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Uma entrega (obrigação × competência) lida do Acessórias. Só datas, situação e se a guia foi lida:
 * comentários e demais campos são descartados (LGPD, docs/regras-negocio.md §6c).
 * Datas vazias, '0000-00-00' ou inválidas viram null.
 */
final readonly class EntregaAcessorias
{
    public const FUSO = 'America/Sao_Paulo';

    public function __construct(
        public string $obrigacao,
        public ?DateTimeImmutable $competencia,
        public string $statusAcs,
        public ?DateTimeImmutable $prazoTecnico,
        public ?DateTimeImmutable $atrasoAPartir,
        public ?DateTimeImmutable $enviadoEm,
        public ?DateTimeImmutable $finalizadoEm,
        public bool $guiaLida,
    ) {}

    /** @param array<string, mixed> $item item de "Entregas" da API */
    public static function daApi(array $item): self
    {
        return new self(
            obrigacao: trim(self::texto($item['Nome'] ?? null)),
            competencia: self::data($item['EntCompetencia'] ?? null),
            statusAcs: trim(self::texto($item['Status'] ?? null)),
            prazoTecnico: self::data($item['EntDtPrazo'] ?? null),
            atrasoAPartir: self::data($item['EntDtAtraso'] ?? null),
            enviadoEm: self::data($item['EntDtEntrega'] ?? null),
            finalizadoEm: self::dataHora($item['EntDtFinalizacao'] ?? null),
            guiaLida: trim(self::texto($item['EntGuiaLida'] ?? null)) !== '',
        );
    }

    /** 'YYYY-MM-DD' (aceita hora depois, que é ignorada) → data à meia-noite em São Paulo. */
    public static function data(mixed $valor): ?DateTimeImmutable
    {
        $valor = substr(trim(self::texto($valor)), 0, 10);

        return self::criar('Y-m-d', $valor);
    }

    /** 'YYYY-MM-DD HH:MM:SS' (ou só a data) → instante em São Paulo. */
    public static function dataHora(mixed $valor): ?DateTimeImmutable
    {
        $valor = trim(self::texto($valor));

        return strlen($valor) === 10 ? self::data($valor) : self::criar('Y-m-d H:i:s', $valor);
    }

    private static function criar(string $formato, string $valor): ?DateTimeImmutable
    {
        if ($valor === '' || str_starts_with($valor, '0000')) {
            return null;
        }
        try {
            $data = CarbonImmutable::createFromFormat('!'.$formato, $valor, self::FUSO);
        } catch (\Throwable) {
            return null;
        }

        // Rejeita datas "corrigidas" pelo PHP (ex.: 2026-02-30 → 2026-03-02).
        return $data instanceof DateTimeImmutable && $data->format($formato) === $valor ? $data : null;
    }

    private static function texto(mixed $valor): string
    {
        return is_scalar($valor) ? (string) $valor : '';
    }
}
