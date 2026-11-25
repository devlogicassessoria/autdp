<?php

namespace App\Domain\Acessorias;

use DateTimeImmutable;

/**
 * Saída do InterpretadorHistorico: eventos em ordem cronológica e o resumo de envio/visualização.
 * Sem dado pessoal (ver EventoHistorico).
 */
final readonly class HistoricoInterpretado
{
    public function __construct(
        /** @var list<EventoHistorico> */
        public array $eventos = [],
        public ?DateTimeImmutable $primeiraVisualizacaoEm = null,
        public ?DateTimeImmutable $ultimaVisualizacaoEm = null,
        public int $visualizacoes = 0,
        /** Último envio da guia segundo o histórico. */
        public ?DateTimeImmutable $enviadaEm = null,
        /** Canal do último envio (EventoHistorico::CANAIS_ENVIO) ou null se o histórico não diz. */
        public ?string $canalEnvio = null,
    ) {}

    /** @param list<EventoHistorico> $eventos já em ordem cronológica */
    public static function deEventos(array $eventos): self
    {
        $visualizacoes = array_values(array_filter($eventos, fn (EventoHistorico $e) => $e->tipo === EventoHistorico::VISUALIZACAO));
        $envios = array_values(array_filter($eventos, fn (EventoHistorico $e) => $e->tipo === EventoHistorico::ENVIO));
        $ultimoEnvio = $envios === [] ? null : $envios[count($envios) - 1];

        return new self(
            eventos: $eventos,
            primeiraVisualizacaoEm: $visualizacoes[0]->ocorridoEm ?? null,
            ultimaVisualizacaoEm: $visualizacoes === [] ? null : $visualizacoes[count($visualizacoes) - 1]->ocorridoEm,
            visualizacoes: count($visualizacoes),
            enviadaEm: $ultimoEnvio?->ocorridoEm,
            canalEnvio: $ultimoEnvio?->canal,
        );
    }
}
