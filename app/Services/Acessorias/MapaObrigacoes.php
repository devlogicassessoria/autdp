<?php

namespace App\Services\Acessorias;

/**
 * Obrigação do Acessórias → serviços internos (config dp.acessorias.mapa, docs/regras-negocio.md §6c).
 * Comparação exata do nome, como vem do Acessórias (ex.: 'RecibodePagamento', sem espaços).
 */
final class MapaObrigacoes
{
    /** @var array<string, list<string>> serviço → nomes no Acessórias */
    private array $mapa;

    /** @param array<string, list<string>>|null $mapa null = config('dp.acessorias.mapa') */
    public function __construct(?array $mapa = null)
    {
        $this->mapa = $mapa ?? (array) config('dp.acessorias.mapa', []);
    }

    /** @return list<string> códigos de serviço (vazio se a obrigação não está no mapa) */
    public function servicosDe(string $nomeObrigacao): array
    {
        $servicos = [];
        foreach ($this->mapa as $servico => $nomes) {
            if (in_array($nomeObrigacao, (array) $nomes, true)) {
                $servicos[] = (string) $servico;
            }
        }

        return $servicos;
    }
}
