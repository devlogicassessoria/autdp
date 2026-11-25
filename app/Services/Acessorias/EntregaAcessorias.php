<?php

namespace App\Services\Acessorias;

use App\Domain\Acessorias\EventoHistorico;
use App\Domain\Acessorias\HistoricoInterpretado;
use App\Domain\Acessorias\InterpretadorHistorico;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Uma entrega (obrigação × competência) lida do Acessórias. Só datas, situação, se a guia foi lida, o id da
 * entrega (EntID), quem a entregou no escritório e o histórico JÁ INTERPRETADO (InterpretadorHistorico).
 * O texto cru dos comentários, e-mails e demais campos são descartados aqui (LGPD, docs/regras-negocio.md §6c).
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
        /** Config.EntID: id único e estável da entrega no Acessórias (null se a API não mandar). */
        public ?int $entId = null,
        /** Funcionário do escritório que fez a entrega (dado interno; nunca o cliente). */
        public ?string $responsavelEntrega = null,
        /** Histórico interpretado: eventos e resumo de envio/visualização, sem dado pessoal. */
        public HistoricoInterpretado $historico = new HistoricoInterpretado,
    ) {}

    /** @return list<EventoHistorico> */
    public function eventos(): array
    {
        return $this->historico->eventos;
    }

    /** @param array<string, mixed> $item item de "Entregas" da API */
    public static function daApi(array $item): self
    {
        $config = $item['Config'] ?? null;
        if (is_array($config) && array_is_list($config)) {
            $config = $config[0] ?? null;
        }
        $config = is_array($config) ? $config : [];

        return new self(
            obrigacao: trim(self::texto($item['Nome'] ?? null)),
            competencia: self::data($item['EntCompetencia'] ?? null),
            statusAcs: trim(self::texto($item['Status'] ?? null)),
            prazoTecnico: self::data($item['EntDtPrazo'] ?? null),
            atrasoAPartir: self::data($item['EntDtAtraso'] ?? null),
            enviadoEm: self::data($item['EntDtEntrega'] ?? null),
            finalizadoEm: self::dataHora($item['EntDtFinalizacao'] ?? null),
            guiaLida: trim(self::texto($item['EntGuiaLida'] ?? null)) !== '',
            entId: self::id($config['EntID'] ?? $item['EntID'] ?? null),
            responsavelEntrega: self::nome($config['RespEntrega'] ?? $item['RespEntrega'] ?? null),
            historico: (new InterpretadorHistorico)->interpretar($item['Comentarios'] ?? null),
        );
    }

    private static function id(mixed $valor): ?int
    {
        $valor = trim(self::texto($valor));

        return ctype_digit($valor) && (int) $valor > 0 && strlen($valor) <= 18 ? (int) $valor : null;
    }

    /** Nome do funcionário: espaços normalizados, até 120 caracteres; e-mail não é nome (descartado). */
    private static function nome(mixed $valor): ?string
    {
        $valor = trim((string) preg_replace('/\s+/u', ' ', mb_scrub(self::texto($valor), 'UTF-8')));
        if ($valor === '' || str_contains($valor, '@')) {
            return null;
        }

        return mb_substr($valor, 0, 120);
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
