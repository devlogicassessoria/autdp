<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Uma linha de acessorias_entregas (fotografia do Acessórias). Prazos daqui são só informativos (§6c).
 * Inclui o resumo do histórico (envio/visualizações), o acompanhamento da leitura (acessorias_leituras)
 * e a linha do tempo (acessorias_entrega_eventos). Os textos de tela saem daqui: a view só exibe.
 */
final readonly class EntregaFotografia
{
    public const FUSO = 'America/Sao_Paulo';

    public function __construct(
        public string $obrigacao,
        public string $statusAcs,
        public ?DateTimeImmutable $prazoTecnico,
        public ?DateTimeImmutable $atrasoAPartir,
        public ?DateTimeImmutable $enviadoEm,
        public ?Carbon $finalizadoEm,
        public bool $guiaLida,
        public ?int $entId = null,
        /** Funcionário do escritório que fez a entrega (dado interno). */
        public ?string $responsavelEntrega = null,
        /** Último envio da guia segundo o histórico (≠ enviadoEm, que é o EntDtEntrega). */
        public ?Carbon $enviadaEm = null,
        public ?string $canalEnvio = null,
        public ?Carbon $primeiraVisualizacaoEm = null,
        public ?Carbon $ultimaVisualizacaoEm = null,
        public int $visualizacoes = 0,
        // acessorias_leituras (persistente)
        public ?Carbon $naoLidaVistoEm = null,
        public ?Carbon $lidaDetectadaEm = null,
        public bool $lidaNoPrimeiroAcompanhamento = false,
        /** @var list<EventoHistorico> */
        public array $eventos = [],
    ) {}

    /**
     * @param  object  $linha  linha de acessorias_entregas, opcionalmente com leitura_* (LEFT JOIN acessorias_leituras)
     * @param  list<EventoHistorico>  $eventos
     */
    public static function daLinha(object $linha, array $eventos = []): self
    {
        $instante = fn (string $campo) => isset($linha->{$campo}) ? Carbon::parse((string) $linha->{$campo})->timezone(self::FUSO) : null;

        return new self(
            (string) $linha->obrigacao,
            (string) $linha->status_acs,
            $linha->prazo_tecnico === null ? null : Data::de((string) $linha->prazo_tecnico),
            $linha->atraso_a_partir === null ? null : Data::de((string) $linha->atraso_a_partir),
            $linha->enviado_em === null ? null : Data::de((string) $linha->enviado_em),
            $linha->finalizado_em === null ? null : Carbon::parse((string) $linha->finalizado_em),
            (bool) $linha->guia_lida,
            entId: isset($linha->ent_id) ? (int) $linha->ent_id : null,
            responsavelEntrega: isset($linha->responsavel_entrega) ? (string) $linha->responsavel_entrega : null,
            enviadaEm: $instante('enviada_em'),
            canalEnvio: isset($linha->canal_envio) ? (string) $linha->canal_envio : null,
            primeiraVisualizacaoEm: $instante('primeira_visualizacao_em'),
            ultimaVisualizacaoEm: $instante('ultima_visualizacao_em'),
            visualizacoes: (int) ($linha->visualizacoes ?? 0),
            naoLidaVistoEm: $instante('leitura_nao_lida_visto_em'),
            lidaDetectadaEm: $instante('leitura_lida_detectada_em'),
            lidaNoPrimeiroAcompanhamento: (bool) ($linha->leitura_lida_no_primeiro_acompanhamento ?? false),
            eventos: $eventos,
        );
    }

    public function paraClassificador(): EntregaConferida
    {
        return new EntregaConferida($this->statusAcs, $this->enviadoEm, $this->guiaLida);
    }

    /**
     * Texto da coluna "Visualização" (§6c): exata pelo histórico; senão detectada pelo sistema; senão o que se sabe.
     */
    public function visualizacao(): string
    {
        if ($this->visualizacoes > 0 && $this->primeiraVisualizacaoEm !== null) {
            $texto = 'Visualizada em '.self::dataHora($this->primeiraVisualizacaoEm).$this->sufixoCanalVisualizacao();
            if ($this->visualizacoes > 1 && $this->ultimaVisualizacaoEm !== null) {
                $texto .= ' · '.$this->visualizacoes.' visualizações, última '.self::diaHora($this->ultimaVisualizacaoEm);
            }

            return $texto;
        }

        if (! $this->guiaLida) {
            return 'Não visualizada';
        }

        if ($this->lidaNoPrimeiroAcompanhamento) {
            return 'Lida (antes do acompanhamento)';
        }

        if ($this->lidaDetectadaEm !== null && $this->naoLidaVistoEm !== null) {
            return 'Lida entre '.self::diaHora($this->naoLidaVistoEm).' e '.self::diaHora($this->lidaDetectadaEm).' (detectado pelo sistema)';
        }

        return 'Lida — data não informada';
    }

    /** "Enviada em dd/mm hh:mm (canal)" pelo histórico; null se o histórico não registra envio. */
    public function envio(): ?string
    {
        if ($this->enviadaEm === null) {
            return null;
        }
        $canal = EventoHistorico::rotuloCanal($this->canalEnvio);

        return 'Enviada em '.self::diaHora($this->enviadaEm).($canal === null ? '' : " ({$canal})");
    }

    public function entreguePor(): ?string
    {
        return $this->responsavelEntrega === null || $this->responsavelEntrega === '' ? null : 'Entregue por '.$this->responsavelEntrega;
    }

    /**
     * Linha do tempo pronta para exibir (ordem cronológica).
     *
     * @return list<array{quando: string, tipo: string, dePara: ?string, canal: ?string, anexo: ?string}>
     */
    public function linhaDoTempo(): array
    {
        return array_map(fn (EventoHistorico $e) => [
            'quando' => self::dataHora($e->ocorridoEm),
            'tipo' => EventoHistorico::rotuloTipo($e->tipo),
            'dePara' => $e->tipo === EventoHistorico::STATUS
                ? (($e->statusDe ?? '?').' → '.($e->statusPara ?? '?'))
                : null,
            'canal' => EventoHistorico::rotuloCanal($e->canal),
            'anexo' => $e->comAnexo === null ? null : ($e->comAnexo ? 'sim' : 'não'),
        ], $this->eventos);
    }

    private function sufixoCanalVisualizacao(): string
    {
        foreach ($this->eventos as $e) {
            if ($e->tipo === EventoHistorico::VISUALIZACAO) {
                $canal = EventoHistorico::rotuloCanal($e->canal);

                return $canal === null ? '' : " ({$canal})";
            }
        }

        // Sem a linha do tempo carregada não se sabe o canal: omite o sufixo em vez de supor.
        return '';
    }

    private static function dataHora(DateTimeInterface $d): string
    {
        return Carbon::instance($d)->timezone(self::FUSO)->format('d/m/Y H:i');
    }

    private static function diaHora(DateTimeInterface $d): string
    {
        return Carbon::instance($d)->timezone(self::FUSO)->format('d/m H:i');
    }
}
