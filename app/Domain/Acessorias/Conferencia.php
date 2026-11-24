<?php

namespace App\Domain\Acessorias;

use DateTimeImmutable;

/**
 * Conferência DP × Acessórias de uma competência (resultado de MontarConferencia).
 */
final readonly class Conferencia
{
    public function __construct(
        public DateTimeImmutable $competencia,
        /** A competência existe no sistema (foi aberta). */
        public bool $competenciaExiste,
        public bool $competenciaFechada,
        /** Última linha de acessorias_sincronizacoes da competência (id, origem, situacao, iniciada_em, concluida_em, contadores, mensagem_erro) ou null. */
        public ?object $ultimaSincronizacao,
        /** @var list<LinhaConferencia> */
        public array $linhas,
    ) {}

    /**
     * Contagem por situação × serviço (todas as situações, na ordem do §6c).
     *
     * @return array<string, array<string, int>> situação → serviço → quantidade
     */
    public function contagemPorSituacao(): array
    {
        $contagem = [];
        foreach (array_keys(SituacaoConferencia::ROTULOS) as $situacao) {
            $contagem[$situacao] = array_fill_keys(SincronizarConferencia::SERVICOS, 0);
        }
        foreach ($this->linhas as $linha) {
            $contagem[$linha->situacao()][$linha->servico] = ($contagem[$linha->situacao()][$linha->servico] ?? 0) + 1;
        }

        return $contagem;
    }

    /**
     * @return array<string, array<string, int>> alerta → serviço → quantidade
     */
    public function contagemPorAlerta(): array
    {
        $contagem = [];
        foreach (array_keys(AlertaConferencia::ROTULOS) as $alerta) {
            $contagem[$alerta] = array_fill_keys(SincronizarConferencia::SERVICOS, 0);
        }
        foreach ($this->linhas as $linha) {
            foreach ($linha->resultado->alertas as $alerta) {
                $contagem[$alerta][$linha->servico] = ($contagem[$alerta][$linha->servico] ?? 0) + 1;
            }
        }

        return $contagem;
    }

    /**
     * @return array<string, int> motivo de "verificar" → quantidade de linhas
     */
    public function contagemPorMotivo(): array
    {
        $contagem = [];
        foreach ($this->linhas as $linha) {
            foreach ($linha->resultado->motivos as $motivo) {
                $contagem[$motivo] = ($contagem[$motivo] ?? 0) + 1;
            }
        }

        return $contagem;
    }
}
